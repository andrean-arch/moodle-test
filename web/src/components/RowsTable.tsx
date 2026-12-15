import { useEffect, useState } from 'react'
import { ACTIONS, REASONS, fetchRows, type Page, type PreviewRow, type RowFilters } from '../api'
import { errorMessage } from '../errors'
import { Pager } from './Pager'

const PAGE_SIZE = 50

interface Props {
  previewId: string
  filters: RowFilters
  onFiltersChange: (filters: RowFilters) => void
}

/** Remount with a new `key` when the filters change so paging starts from the top. */
export function RowsTable({ previewId, filters, onFiltersChange }: Props) {
  const [offset, setOffset] = useState(0)
  const [page, setPage] = useState<Page<PreviewRow> | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    fetchRows(previewId, filters, offset, PAGE_SIZE, controller.signal).then(
      (result) => {
        setPage(result)
        setError(null)
      },
      (cause: unknown) => {
        if (!controller.signal.aborted) setError(errorMessage(cause))
      },
    )
    return () => controller.abort()
  }, [previewId, filters, offset])

  return (
    <section className="panel">
      <div className="toolbar">
        <h2>Rows</h2>
        <label>
          Action{' '}
          <select
            value={filters.action}
            onChange={(e) => onFiltersChange({ ...filters, action: e.target.value as RowFilters['action'] })}
          >
            <option value="">all</option>
            {ACTIONS.map((a) => (
              <option key={a} value={a}>
                {a}
              </option>
            ))}
          </select>
        </label>
        <label>
          Reason{' '}
          <select
            value={filters.reason}
            onChange={(e) => onFiltersChange({ ...filters, reason: e.target.value as RowFilters['reason'] })}
          >
            <option value="">all</option>
            {REASONS.map((r) => (
              <option key={r} value={r}>
                {r}
              </option>
            ))}
          </select>
        </label>
        {page && <Pager offset={offset} pageSize={PAGE_SIZE} total={page.total} onChange={setOffset} />}
      </div>

      {error && <p className="error">{error}</p>}
      {page && page.total === 0 && <p className="muted">No rows match these filters.</p>}
      {page && page.total > 0 && (
        <table>
          <thead>
            <tr>
              <th>Line</th>
              <th>Action</th>
              <th>Reason</th>
              <th>Email</th>
              <th>Course</th>
              <th>Why</th>
            </tr>
          </thead>
          <tbody>
            {page.items.map((row) => (
              <tr key={row.line}>
                <td className="num">{row.line}</td>
                <td>
                  <span className={`badge badge-${row.action}`}>{row.action}</span>
                </td>
                <td>
                  <code>{row.reason}</code>
                </td>
                <td>{row.email ?? row.raw?.email ?? ''}</td>
                <td>{row.course_code ?? row.raw?.course_code ?? ''}</td>
                <td>
                  <RowDetail row={row} />
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </section>
  )
}

function RowDetail({ row }: { row: PreviewRow }) {
  const changes = Object.entries(row.changes)
  return (
    <>
      {changes.length > 0 ? (
        <ul className="changes">
          {changes.map(([field, change]) => (
            <li key={field}>
              <strong>{field}</strong>: {change.from} → {change.to}
            </li>
          ))}
        </ul>
      ) : (
        <span>{row.message}</span>
      )}
      {row.raw && (
        <details>
          <summary>original values</summary>
          <dl className="raw">
            {Object.entries(row.raw).map(([column, value]) => (
              <div key={column}>
                <dt>{column}</dt>
                <dd>{value === '' ? <em>empty</em> : value}</dd>
              </div>
            ))}
          </dl>
        </details>
      )}
    </>
  )
}
