import { useEffect, useState } from 'react'
import { fetchRemovals, type Page, type Removal } from '../api'
import { errorMessage } from '../errors'
import { Pager } from './Pager'

const PAGE_SIZE = 20

interface Props {
  previewId: string
  count: number
  applied: boolean
}

export function RemovalsPanel({ previewId, count, applied }: Props) {
  const [offset, setOffset] = useState(0)
  const [page, setPage] = useState<Page<Removal> | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    fetchRemovals(previewId, offset, PAGE_SIZE, controller.signal).then(setPage, (cause: unknown) => {
      if (!controller.signal.aborted) setError(errorMessage(cause))
    })
    return () => controller.abort()
  }, [previewId, offset])

  return (
    <section className="panel warning-panel">
      <div className="toolbar">
        <h2>
          {count.toLocaleString()} stored enrolment{count === 1 ? '' : 's'} {applied ? 'were' : 'will be'} deleted
        </h2>
        {page && <Pager offset={offset} pageSize={PAGE_SIZE} total={page.total} onChange={setOffset} />}
      </div>
      <p className="muted">
        The file is the source of truth: enrolments whose email and course appear nowhere in it are removed. Check this
        list if you uploaded a partial export.
      </p>
      {error && <p className="error">{error}</p>}
      {page && (
        <table>
          <thead>
            <tr>
              <th>Email</th>
              <th>Course</th>
            </tr>
          </thead>
          <tbody>
            {page.items.map((removal) => (
              <tr key={removal.id}>
                <td>{removal.email}</td>
                <td>{removal.course_code}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </section>
  )
}
