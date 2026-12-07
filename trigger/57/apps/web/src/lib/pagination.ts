/** Meta canônica das listagens API (docs/09 · P2). */
export type ListMeta = {
  page: number
  per_page: number
  total: number
  last_page: number
}

export const LIST_FETCH_PER_PAGE = 100

export function withListQuery(path: string, page = 1, perPage = LIST_FETCH_PER_PAGE): string {
  const sep = path.includes('?') ? '&' : '?'
  return `${path}${sep}page=${page}&per_page=${perPage}`
}

/** true quando a API tem mais registros do que vieram nesta página. */
export function listTruncated(meta: ListMeta | null | undefined, loaded: number): boolean {
  if (!meta) return false
  return meta.total > loaded
}
