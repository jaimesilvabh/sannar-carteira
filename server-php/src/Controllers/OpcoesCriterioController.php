<?php

namespace Sannar\Controllers;

use Sannar\Audit;
use Sannar\Auth;
use Sannar\Database;
use Sannar\Http;
use Sannar\HttpException;
use Sannar\Rbac;
use Sannar\Services\OpcoesCriterio;
use Sannar\Uuid;

/**
 * Incluir, editar e excluir as opções de resposta de um critério.
 *
 * Regras para não bagunçar clientes já avaliados:
 * - Mudar só o texto: nada muda no cálculo.
 * - Mudar a nota: os clientes que tinham escolhido essa opção continuam nela, com a nota nova
 *   (o nível deles pode mudar — a tela avisa quantos são antes de salvar).
 * - Excluir uma opção que algum cliente usa: obrigatório dizer para qual outra opção esses clientes
 *   vão (substituirPorId). Sem isso a exclusão é recusada, para nenhum cliente ficar com uma
 *   resposta que não existe mais.
 * - Cada critério precisa manter pelo menos 2 opções.
 */
class OpcoesCriterioController
{
    public static function list(array $params): void
    {
        Auth::requireAuth();
        $criterio = self::criterioOu404($params['id']);
        Rbac::assertNucleoAccess($criterio['nucleoId']);
        Http::json(self::comUso($criterio['id']));
    }

    public static function create(array $params): void
    {
        Auth::requireRole('DIRECAO', 'LIDER_NUCLEO');
        $criterio = self::criterioOu404($params['id']);
        Rbac::assertNucleoAccess($criterio['nucleoId']);
        $body = Http::body();

        $valor = self::validarNota(Http::required($body, 'valor'));
        $descricao = self::validarDescricao($body['descricao'] ?? '');
        if (in_array($valor, OpcoesCriterio::notasValidas($criterio['id']), true)) {
            throw new HttpException(400, "Já existe uma opção com a nota {$valor} neste critério.");
        }

        $id = Uuid::v4();
        Database::get()->prepare('INSERT INTO opcaocriterio (id, criterioId, valor, descricao) VALUES (?, ?, ?, ?)')
            ->execute([$id, $criterio['id'], $valor, $descricao]);
        $opcao = OpcoesCriterio::find($id);
        Audit::registrar('CRIAR', 'OpcaoCriterio', $id, $opcao);
        Http::json($opcao, 201);
    }

    public static function update(array $params): void
    {
        Auth::requireRole('DIRECAO', 'LIDER_NUCLEO');
        $criterio = self::criterioOu404($params['id']);
        Rbac::assertNucleoAccess($criterio['nucleoId']);
        $opcao = self::opcaoOu404($params['opcaoId'], $criterio['id']);
        $body = Http::body();

        $novoValor = array_key_exists('valor', $body) ? self::validarNota($body['valor']) : $opcao['valor'];
        $novaDescricao = array_key_exists('descricao', $body) ? self::validarDescricao($body['descricao']) : $opcao['descricao'];

        $pdo = Database::get();
        $clientesAfetados = 0;
        if ($novoValor !== $opcao['valor']) {
            if (in_array($novoValor, OpcoesCriterio::notasValidas($criterio['id']), true)) {
                throw new HttpException(400, "Já existe uma opção com a nota {$novoValor} neste critério.");
            }
            $clientesAfetados = OpcoesCriterio::clientesComNota($criterio['id'], $opcao['valor']);
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE opcaocriterio SET valor = ?, descricao = ? WHERE id = ?')
                    ->execute([$novoValor, $novaDescricao, $opcao['id']]);
                // Quem tinha escolhido esta opção continua nela, agora com a nota nova.
                $pdo->prepare('UPDATE pontuacaocriteriocliente SET valor = ? WHERE criterioId = ? AND valor = ?')
                    ->execute([$novoValor, $criterio['id'], $opcao['valor']]);
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        } else {
            $pdo->prepare('UPDATE opcaocriterio SET descricao = ? WHERE id = ?')->execute([$novaDescricao, $opcao['id']]);
        }

        Audit::registrar('ATUALIZAR', 'OpcaoCriterio', $opcao['id'], [
            'antes' => $opcao, 'valor' => $novoValor, 'descricao' => $novaDescricao, 'clientesAfetados' => $clientesAfetados,
        ]);
        Http::json(['opcao' => OpcoesCriterio::find($opcao['id']), 'clientesAfetados' => $clientesAfetados]);
    }

    public static function delete(array $params): void
    {
        Auth::requireRole('DIRECAO', 'LIDER_NUCLEO');
        $criterio = self::criterioOu404($params['id']);
        Rbac::assertNucleoAccess($criterio['nucleoId']);
        $opcao = self::opcaoOu404($params['opcaoId'], $criterio['id']);

        $opcoes = OpcoesCriterio::doCriterio($criterio['id']);
        if (count($opcoes) <= OpcoesCriterio::MIN_OPCOES) {
            throw new HttpException(400, 'O critério precisa ter pelo menos ' . OpcoesCriterio::MIN_OPCOES . ' opções de resposta.');
        }

        $emUso = OpcoesCriterio::clientesComNota($criterio['id'], $opcao['valor']);
        $substituirPorId = Http::query('substituirPorId');
        $destino = null;
        if ($emUso > 0) {
            if (!$substituirPorId) {
                throw new HttpException(409, "{$emUso} cliente(s) estão avaliados com esta opção. Escolha para qual opção eles devem ir antes de excluir.");
            }
            $destino = self::opcaoOu404($substituirPorId, $criterio['id']);
            if ($destino['id'] === $opcao['id']) {
                throw new HttpException(400, 'Escolha uma opção diferente da que será excluída.');
            }
        }

        $pdo = Database::get();
        $pdo->beginTransaction();
        try {
            if ($destino) {
                $pdo->prepare('UPDATE pontuacaocriteriocliente SET valor = ? WHERE criterioId = ? AND valor = ?')
                    ->execute([$destino['valor'], $criterio['id'], $opcao['valor']]);
            }
            $pdo->prepare('DELETE FROM opcaocriterio WHERE id = ?')->execute([$opcao['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        Audit::registrar('EXCLUIR', 'OpcaoCriterio', $opcao['id'], [
            'opcao' => $opcao, 'clientesMovidos' => $emUso, 'movidosPara' => $destino,
        ]);
        Http::json(['ok' => true, 'clientesMovidos' => $emUso]);
    }

    /** Opções do critério com o nº de clientes que usam cada uma (para a tela avisar antes de mudar). */
    public static function comUso(string $criterioId): array
    {
        $opcoes = OpcoesCriterio::doCriterio($criterioId);
        $stmt = Database::get()->prepare('SELECT valor, COUNT(DISTINCT clienteId) AS n FROM pontuacaocriteriocliente WHERE criterioId = ? GROUP BY valor');
        $stmt->execute([$criterioId]);
        $uso = [];
        foreach ($stmt->fetchAll() as $r) {
            $uso[(int) $r['valor']] = (int) $r['n'];
        }
        return array_map(fn($o) => $o + ['clientesUsando' => $uso[$o['valor']] ?? 0], $opcoes);
    }

    private static function criterioOu404(string $id): array
    {
        $criterio = CriteriosController::find($id);
        if (!$criterio) {
            throw new HttpException(404, 'Critério não encontrado');
        }
        return $criterio;
    }

    private static function opcaoOu404(string $opcaoId, string $criterioId): array
    {
        $opcao = OpcoesCriterio::find($opcaoId);
        if (!$opcao || $opcao['criterioId'] !== $criterioId) {
            throw new HttpException(404, 'Opção não encontrada');
        }
        return $opcao;
    }

    private static function validarNota(mixed $v): int
    {
        if (!is_numeric($v) || (float) $v != (int) $v) {
            throw new HttpException(400, 'A nota deve ser um número inteiro.');
        }
        $n = (int) $v;
        if ($n < OpcoesCriterio::NOTA_MIN || $n > OpcoesCriterio::NOTA_MAX) {
            throw new HttpException(400, 'A nota deve estar entre ' . OpcoesCriterio::NOTA_MIN . ' e ' . OpcoesCriterio::NOTA_MAX . '.');
        }
        return $n;
    }

    private static function validarDescricao(mixed $v): string
    {
        $s = trim((string) ($v ?? ''));
        if (mb_strlen($s) > 255) {
            throw new HttpException(400, 'O texto da opção pode ter no máximo 255 caracteres.');
        }
        return $s;
    }
}
