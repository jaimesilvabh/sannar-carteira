<?php

namespace Sannar\Services;

use Sannar\Database;
use Sannar\Uuid;

/**
 * Opções de resposta de cada critério do cliente (ex.: "1 - 0 a 5 funcionários").
 *
 * Cada opção tem uma nota (valor inteiro que entra no cálculo: nota × peso) e um texto. A pontuação
 * do cliente continua gravada como nota em pontuacaocriteriocliente.valor, então o cálculo não muda.
 *
 * A tabela é criada e as 5 opções padrão (notas 1 a 5) são geradas automaticamente na primeira vez
 * que o sistema precisa delas — assim a atualização funciona só copiando os arquivos para a
 * hospedagem, sem precisar rodar SQL à mão.
 */
class OpcoesCriterio
{
    public const NOTA_MIN = 0;
    public const NOTA_MAX = 100;
    public const MIN_OPCOES = 2;

    private static bool $tabelaGarantida = false;

    public static function garantirTabela(): void
    {
        if (self::$tabelaGarantida) {
            return;
        }
        Database::get()->exec(
            'CREATE TABLE IF NOT EXISTS opcaocriterio (
              id CHAR(36) PRIMARY KEY,
              criterioId CHAR(36) NOT NULL,
              valor INT NOT NULL,
              descricao VARCHAR(255) NOT NULL DEFAULT \'\',
              createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_opcao_criterio_valor (criterioId, valor),
              FOREIGN KEY (criterioId) REFERENCES criteriocliente(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        self::$tabelaGarantida = true;
    }

    /** Cria as 5 opções padrão (notas 1 a 5, sem texto) para o critério, se ele ainda não tiver nenhuma. */
    public static function criarPadraoSeVazio(string $criterioId): void
    {
        self::garantirTabela();
        $pdo = Database::get();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM opcaocriterio WHERE criterioId = ?');
        $stmt->execute([$criterioId]);
        if ((int) $stmt->fetchColumn() > 0) {
            return;
        }
        $ins = $pdo->prepare('INSERT IGNORE INTO opcaocriterio (id, criterioId, valor, descricao) VALUES (?, ?, ?, \'\')');
        for ($v = 1; $v <= 5; $v++) {
            $ins->execute([Uuid::v4(), $criterioId, $v]);
        }
    }

    /**
     * Opções de vários critérios de uma vez, ordenadas pela nota. Critérios sem nenhuma opção
     * recebem as 5 padrão na hora.
     *
     * @return array<string, array<int, array{id:string, criterioId:string, valor:int, descricao:string}>>
     */
    public static function porCriterios(array $criterioIds): array
    {
        self::garantirTabela();
        $mapa = array_fill_keys($criterioIds, []);
        if (count($criterioIds) === 0) {
            return $mapa;
        }
        $pdo = Database::get();
        $ph = implode(',', array_fill(0, count($criterioIds), '?'));
        $sql = "SELECT id, criterioId, valor, descricao FROM opcaocriterio WHERE criterioId IN ($ph) ORDER BY valor ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_values($criterioIds));
        $linhas = $stmt->fetchAll();
        foreach ($linhas as $l) {
            $mapa[$l['criterioId']][] = self::formatar($l);
        }

        $vazios = array_keys(array_filter($mapa, fn($ops) => count($ops) === 0));
        if (count($vazios) > 0) {
            foreach ($vazios as $cid) {
                self::criarPadraoSeVazio($cid);
            }
            $ph2 = implode(',', array_fill(0, count($vazios), '?'));
            $stmt = $pdo->prepare("SELECT id, criterioId, valor, descricao FROM opcaocriterio WHERE criterioId IN ($ph2) ORDER BY valor ASC");
            $stmt->execute($vazios);
            foreach ($stmt->fetchAll() as $l) {
                $mapa[$l['criterioId']][] = self::formatar($l);
            }
        }
        return $mapa;
    }

    /** @return array<int, array{id:string, criterioId:string, valor:int, descricao:string}> */
    public static function doCriterio(string $criterioId): array
    {
        return self::porCriterios([$criterioId])[$criterioId] ?? [];
    }

    /** @return int[] notas válidas do critério */
    public static function notasValidas(string $criterioId): array
    {
        return array_map(fn($o) => $o['valor'], self::doCriterio($criterioId));
    }

    public static function find(string $id): ?array
    {
        self::garantirTabela();
        $stmt = Database::get()->prepare('SELECT id, criterioId, valor, descricao FROM opcaocriterio WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::formatar($row) : null;
    }

    /** Quantos clientes distintos têm (em qualquer lançamento, atual ou histórico) esta nota neste critério. */
    public static function clientesComNota(string $criterioId, int $valor): int
    {
        $stmt = Database::get()->prepare('SELECT COUNT(DISTINCT clienteId) FROM pontuacaocriteriocliente WHERE criterioId = ? AND valor = ?');
        $stmt->execute([$criterioId, $valor]);
        return (int) $stmt->fetchColumn();
    }

    private static function formatar(array $l): array
    {
        return [
            'id' => $l['id'],
            'criterioId' => $l['criterioId'],
            'valor' => (int) $l['valor'],
            'descricao' => (string) $l['descricao'],
        ];
    }
}
