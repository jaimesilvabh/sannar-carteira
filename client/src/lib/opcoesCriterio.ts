export interface OpcaoCriterio {
  id: string;
  criterioId: string;
  valor: number;
  descricao: string;
  clientesUsando?: number;
}

/**
 * Opções de resposta do critério, ordenadas pela nota. Se o servidor ainda não mandar opções
 * (versão antiga do backend), usa as notas padrão 1 a 5 sem texto.
 */
export function opcoesDoCriterio(c: { id: string; opcoes?: OpcaoCriterio[] }): OpcaoCriterio[] {
  if (c.opcoes && c.opcoes.length > 0) return [...c.opcoes].sort((a, b) => a.valor - b.valor);
  return [1, 2, 3, 4, 5].map((v) => ({ id: `padrao-${v}`, criterioId: c.id, valor: v, descricao: "" }));
}

export function rotuloOpcao(o: OpcaoCriterio): string {
  return o.descricao ? `${o.valor} - ${o.descricao}` : String(o.valor);
}
