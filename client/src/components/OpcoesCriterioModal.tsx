import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api } from "../api/client";
import { Modal } from "./Modal";
import type { OpcaoCriterio } from "../lib/opcoesCriterio";

/**
 * Incluir, editar e excluir as opções de resposta de um critério.
 * Avisa antes de mexer em opção que já tem clientes avaliados.
 */
export function OpcoesCriterioModal({
  criterio,
  nucleoId,
  onClose,
}: {
  criterio: { id: string; nome: string };
  nucleoId: string;
  onClose: () => void;
}) {
  const qc = useQueryClient();
  const chave = ["criterio-opcoes", criterio.id];
  const { data: opcoes = [], isLoading } = useQuery({
    queryKey: chave,
    queryFn: () => api.get<OpcaoCriterio[]>(`/criterios/${criterio.id}/opcoes`),
  });
  const [erro, setErro] = useState<string | null>(null);
  const [aviso, setAviso] = useState<string | null>(null);
  const [excluindo, setExcluindo] = useState<OpcaoCriterio | null>(null);
  const [nova, setNova] = useState({ valor: "", descricao: "" });

  function atualizarTudo() {
    qc.invalidateQueries({ queryKey: chave });
    qc.invalidateQueries({ queryKey: ["criterios", nucleoId] });
    qc.invalidateQueries({ queryKey: ["clientes", nucleoId] });
    qc.invalidateQueries({ queryKey: ["cliente"] });
  }
  const tratarErro = (e: Error) => {
    setAviso(null);
    setErro(e.message);
  };

  const criar = useMutation({
    mutationFn: () => api.post(`/criterios/${criterio.id}/opcoes`, { valor: Number(nova.valor), descricao: nova.descricao }),
    onSuccess: () => {
      setErro(null);
      setAviso("Opção incluída.");
      setNova({ valor: "", descricao: "" });
      atualizarTudo();
    },
    onError: tratarErro,
  });

  const salvar = useMutation({
    mutationFn: (p: { opcao: OpcaoCriterio; valor: number; descricao: string }) =>
      api.put<{ clientesAfetados: number }>(`/criterios/${criterio.id}/opcoes/${p.opcao.id}`, { valor: p.valor, descricao: p.descricao }),
    onSuccess: (r) => {
      setErro(null);
      setAviso(r.clientesAfetados > 0 ? `Opção salva. ${r.clientesAfetados} cliente(s) passaram a usar a nota nova.` : "Opção salva.");
      atualizarTudo();
    },
    onError: tratarErro,
  });

  const excluir = useMutation({
    mutationFn: (p: { opcao: OpcaoCriterio; substituirPorId?: string }) =>
      api.delete<{ clientesMovidos: number }>(
        `/criterios/${criterio.id}/opcoes/${p.opcao.id}${p.substituirPorId ? `?substituirPorId=${encodeURIComponent(p.substituirPorId)}` : ""}`,
      ),
    onSuccess: (r) => {
      setErro(null);
      setExcluindo(null);
      setAviso(r.clientesMovidos > 0 ? `Opção excluída. ${r.clientesMovidos} cliente(s) foram movidos para a opção escolhida.` : "Opção excluída.");
      atualizarTudo();
    },
    onError: tratarErro,
  });

  const notaNovaInvalida = nova.valor.trim() === "" || !Number.isInteger(Number(nova.valor));

  return (
    <Modal open onClose={onClose} title={`Opções de resposta — ${criterio.nome}`} wide>
      <p className="mb-3 text-xs text-slate-500">
        A nota é o número que entra no cálculo (nota × peso do critério). O texto é o que aparece na hora de avaliar o
        cliente. Se mudar notas, confira depois as faixas N1–N4 em "Faixas de Nível (Cliente)".
      </p>

      {erro && <p className="mb-3 rounded bg-red-50 px-3 py-2 text-xs text-red-700">{erro}</p>}
      {aviso && <p className="mb-3 rounded bg-emerald-50 px-3 py-2 text-xs text-emerald-700">{aviso}</p>}

      {isLoading ? (
        <p className="text-sm text-slate-500">Carregando...</p>
      ) : (
        <table className="w-full text-sm">
          <thead>
            <tr className="border-b border-slate-100 text-left text-xs font-medium text-slate-500">
              <th className="pb-2 w-20">Nota</th>
              <th className="pb-2">Texto da opção</th>
              <th className="pb-2 w-24">Clientes</th>
              <th className="pb-2 w-36"></th>
            </tr>
          </thead>
          <tbody>
            {opcoes.map((o) => (
              <LinhaOpcao
                key={`${o.id}-${o.valor}-${o.descricao}`}
                opcao={o}
                podeExcluir={opcoes.length > 2}
                ocupado={salvar.isPending || excluir.isPending}
                onSalvar={(valor, descricao) => {
                  if (valor !== o.valor && (o.clientesUsando ?? 0) > 0) {
                    const ok = window.confirm(
                      `${o.clientesUsando} cliente(s) estão avaliados com esta opção.\n` +
                        `Eles continuam nela, mas a nota muda de ${o.valor} para ${valor}, o que pode mudar o nível (N1–N4) deles.\n\nConfirmar?`,
                    );
                    if (!ok) return;
                  }
                  salvar.mutate({ opcao: o, valor, descricao });
                }}
                onExcluir={() => {
                  setErro(null);
                  setAviso(null);
                  if ((o.clientesUsando ?? 0) > 0) {
                    setExcluindo(o);
                  } else if (window.confirm(`Excluir a opção "${o.valor}${o.descricao ? ` - ${o.descricao}` : ""}"?`)) {
                    excluir.mutate({ opcao: o });
                  }
                }}
              />
            ))}
            <tr>
              <td className="pt-3 pr-2">
                <input
                  className="input"
                  type="number"
                  step="1"
                  placeholder="Nota"
                  value={nova.valor}
                  onChange={(e) => setNova({ ...nova, valor: e.target.value })}
                />
              </td>
              <td className="pt-3 pr-2" colSpan={2}>
                <input
                  className="input"
                  placeholder="Texto da nova opção (ex.: Acima de 200 funcionários)"
                  value={nova.descricao}
                  maxLength={255}
                  onChange={(e) => setNova({ ...nova, descricao: e.target.value })}
                />
              </td>
              <td className="pt-3">
                <button className="btn-primary w-full" disabled={notaNovaInvalida || criar.isPending} onClick={() => criar.mutate()}>
                  Incluir
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      )}

      {excluindo && (
        <ExcluirComSubstituicao
          opcao={excluindo}
          outras={opcoes.filter((x) => x.id !== excluindo.id)}
          carregando={excluir.isPending}
          onCancelar={() => setExcluindo(null)}
          onConfirmar={(substituirPorId) => excluir.mutate({ opcao: excluindo, substituirPorId })}
        />
      )}
    </Modal>
  );
}

function LinhaOpcao({
  opcao,
  podeExcluir,
  ocupado,
  onSalvar,
  onExcluir,
}: {
  opcao: OpcaoCriterio;
  podeExcluir: boolean;
  ocupado: boolean;
  onSalvar: (valor: number, descricao: string) => void;
  onExcluir: () => void;
}) {
  const [valor, setValor] = useState(String(opcao.valor));
  const [descricao, setDescricao] = useState(opcao.descricao);
  const alterado = valor !== String(opcao.valor) || descricao !== opcao.descricao;
  const valido = valor.trim() !== "" && Number.isInteger(Number(valor));

  return (
    <tr className="border-b border-slate-50">
      <td className="py-1.5 pr-2">
        <input className="input" type="number" step="1" value={valor} onChange={(e) => setValor(e.target.value)} />
      </td>
      <td className="py-1.5 pr-2">
        <input className="input" value={descricao} maxLength={255} placeholder="(sem texto)" onChange={(e) => setDescricao(e.target.value)} />
      </td>
      <td className="py-1.5 pr-2 text-xs text-slate-500">{opcao.clientesUsando ?? 0}</td>
      <td className="py-1.5">
        <div className="flex gap-1">
          <button className="btn-primary !px-2 !py-1 !text-xs" disabled={!alterado || !valido || ocupado} onClick={() => onSalvar(Number(valor), descricao.trim())}>
            Salvar
          </button>
          <button
            className="btn-secondary !px-2 !py-1 !text-xs"
            disabled={!podeExcluir || ocupado}
            title={podeExcluir ? "Excluir opção" : "O critério precisa ter pelo menos 2 opções"}
            onClick={onExcluir}
          >
            Excluir
          </button>
        </div>
      </td>
    </tr>
  );
}

function ExcluirComSubstituicao({
  opcao,
  outras,
  carregando,
  onCancelar,
  onConfirmar,
}: {
  opcao: OpcaoCriterio;
  outras: OpcaoCriterio[];
  carregando: boolean;
  onCancelar: () => void;
  onConfirmar: (substituirPorId: string) => void;
}) {
  const [destino, setDestino] = useState("");
  return (
    <div className="mt-4 rounded border border-amber-200 bg-amber-50 p-3 text-sm">
      <p className="mb-2 text-amber-800">
        <strong>{opcao.clientesUsando}</strong> cliente(s) estão avaliados com a opção "{opcao.valor}
        {opcao.descricao ? ` - ${opcao.descricao}` : ""}". Para excluir, escolha para qual opção eles devem ir:
      </p>
      <div className="flex gap-2">
        <select className="input" value={destino} onChange={(e) => setDestino(e.target.value)}>
          <option value="">Selecione...</option>
          {outras.map((o) => (
            <option key={o.id} value={o.id}>
              {o.valor}
              {o.descricao ? ` - ${o.descricao}` : ""}
            </option>
          ))}
        </select>
        <button className="btn-danger shrink-0" disabled={!destino || carregando} onClick={() => onConfirmar(destino)}>
          {carregando ? "Aguarde..." : "Mover e excluir"}
        </button>
        <button className="btn-secondary shrink-0" disabled={carregando} onClick={onCancelar}>
          Cancelar
        </button>
      </div>
    </div>
  );
}
