interface Props {
  offset: number
  pageSize: number
  total: number
  onChange: (offset: number) => void
}

export function Pager({ offset, pageSize, total, onChange }: Props) {
  if (total === 0) return null
  const last = Math.min(offset + pageSize, total)
  return (
    <div className="pager">
      <button type="button" disabled={offset === 0} onClick={() => onChange(Math.max(0, offset - pageSize))}>
        ← Prev
      </button>
      <span>
        {(offset + 1).toLocaleString()}–{last.toLocaleString()} of {total.toLocaleString()}
      </span>
      <button type="button" disabled={last >= total} onClick={() => onChange(offset + pageSize)}>
        Next →
      </button>
    </div>
  )
}
