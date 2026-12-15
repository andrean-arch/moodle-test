import { useState, type FormEvent } from 'react'
import { ApiError, applyPreview, createPreview, rejectsUrl, type Preview, type RowFilters } from './api'
import { RemovalsPanel } from './components/RemovalsPanel'
import { RowsTable } from './components/RowsTable'
import { SummaryCards } from './components/SummaryCards'
import { errorMessage } from './errors'

type Busy = 'previewing' | 'applying' | null

const NO_FILTERS: RowFilters = { action: '', reason: '' }

export default function App() {
  const [file, setFile] = useState<File | null>(null)
  const [preview, setPreview] = useState<Preview | null>(null)
  const [filters, setFilters] = useState<RowFilters>(NO_FILTERS)
  const [busy, setBusy] = useState<Busy>(null)
  const [error, setError] = useState<{ message: string; canRetryPreview: boolean } | null>(null)

  async function runPreview() {
    if (!file) return
    setBusy('previewing')
    setError(null)
    try {
      setPreview(await createPreview(file))
      setFilters(NO_FILTERS)
    } catch (cause) {
      setError({ message: errorMessage(cause), canRetryPreview: false })
    } finally {
      setBusy(null)
    }
  }

  async function runApply() {
    if (!preview) return
    const removals = preview.preview.summary.removals
    if (removals > 0 && !window.confirm(`This will delete ${removals.toLocaleString()} stored enrolment(s). Continue?`)) {
      return
    }
    setBusy('applying')
    setError(null)
    try {
      setPreview(await applyPreview(preview.id))
    } catch (cause) {
      const outdated = cause instanceof ApiError && cause.code === 'preview_outdated'
      setError({ message: errorMessage(cause), canRetryPreview: outdated })
    } finally {
      setBusy(null)
    }
  }

  function onSubmit(event: FormEvent) {
    event.preventDefault()
    void runPreview()
  }

  const report = preview?.apply ?? preview?.preview
  const summary = preview?.preview.summary
  const changes = summary ? summary.actions.create + summary.actions.update + summary.removals : 0

  return (
    <main>
      <header>
        <h1>Enrolment Sync</h1>
        <p className="muted">Upload an SIS export, check what will change, then apply it.</p>
      </header>

      <form className="panel upload" onSubmit={onSubmit}>
        <input
          type="file"
          accept=".csv,text/csv"
          aria-label="CSV file"
          onChange={(e) => {
            setFile(e.target.files?.[0] ?? null)
            setPreview(null)
            setError(null)
          }}
        />
        <button type="submit" disabled={!file || busy !== null}>
          {busy === 'previewing' ? 'Checking file…' : 'Preview'}
        </button>
      </form>

      {error && (
        <div className="error-banner" role="alert">
          <span>{error.message}</span>
          {error.canRetryPreview && (
            <button type="button" onClick={() => void runPreview()} disabled={busy !== null}>
              Preview again
            </button>
          )}
        </div>
      )}

      {preview && summary && report && (
        <>
          <section className="panel">
            <div className="toolbar">
              <h2>
                {preview.file_name} · {summary.rows.toLocaleString()} rows
              </h2>
              <a className="button" href={rejectsUrl(preview.id)} download>
                Download rejects.csv ({(summary.actions.skip + summary.actions.conflict).toLocaleString()})
              </a>
            </div>
            {preview.preview.schema_missing && (
              <p className="muted">The database schema does not exist yet; the preview compares against an empty database.</p>
            )}
            <SummaryCards
              summary={summary}
              selected={filters.action}
              onSelect={(action) => setFilters({ ...filters, action })}
            />
            <ApplyStatus preview={preview} changes={changes} busy={busy} onApply={() => void runApply()} />
          </section>

          {summary.removals > 0 && (
            <RemovalsPanel previewId={preview.id} count={summary.removals} applied={preview.apply !== null} />
          )}

          <RowsTable
            key={`${preview.id}|${filters.action}|${filters.reason}`}
            previewId={preview.id}
            filters={filters}
            onFiltersChange={setFilters}
          />
        </>
      )}
    </main>
  )
}

interface ApplyStatusProps {
  preview: Preview
  changes: number
  busy: Busy
  onApply: () => void
}

function ApplyStatus({ preview, changes, busy, onApply }: ApplyStatusProps) {
  if (preview.apply) {
    const applied = preview.apply.summary
    return (
      <p className="success" role="status">
        Applied at {new Date(preview.apply.applied_at).toLocaleString()}: {applied.actions.create.toLocaleString()}{' '}
        created, {applied.actions.update.toLocaleString()} updated, {applied.removals.toLocaleString()} deleted,{' '}
        {applied.actions.unchanged.toLocaleString()} unchanged. Rows that were skipped or in conflict are in
        rejects.csv.
      </p>
    )
  }
  return (
    <div className="apply">
      <p className="muted">
        Nothing has been written yet.{' '}
        {changes === 0 ? 'Applying this file would not change anything.' : 'Review the rows below, then apply.'}
      </p>
      <button type="button" className="primary" onClick={onApply} disabled={busy !== null}>
        {busy === 'applying' ? 'Applying…' : 'Apply import'}
      </button>
    </div>
  )
}
