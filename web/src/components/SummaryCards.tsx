import { ACTIONS, type Action, type Summary } from '../api'

const DESCRIPTIONS: Record<Action, string> = {
  create: 'new enrolments',
  update: 'stored enrolments that change',
  unchanged: 'already up to date',
  skip: 'not imported (invalid, duplicate or stale)',
  conflict: 'not imported (contradictory rows)',
}

interface Props {
  summary: Summary
  selected: Action | ''
  onSelect: (action: Action | '') => void
}

export function SummaryCards({ summary, selected, onSelect }: Props) {
  return (
    <div className="cards">
      {ACTIONS.map((action) => (
        <button
          key={action}
          type="button"
          className={`card card-${action}${selected === action ? ' selected' : ''}`}
          aria-pressed={selected === action}
          onClick={() => onSelect(selected === action ? '' : action)}
        >
          <span className="card-count">{summary.actions[action].toLocaleString()}</span>
          <span className="card-label">{action}</span>
          <span className="card-hint">{DESCRIPTIONS[action]}</span>
        </button>
      ))}
      <div className={`card card-delete${summary.removals > 0 ? ' warn' : ''}`}>
        <span className="card-count">{summary.removals.toLocaleString()}</span>
        <span className="card-label">delete</span>
        <span className="card-hint">stored enrolments not in the file</span>
      </div>
    </div>
  )
}
