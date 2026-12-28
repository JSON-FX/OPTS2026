import { useId, useState } from 'react'
import { CalendarDays } from 'lucide-react'
import { Button } from '@/Components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle, SheetTrigger } from '@/Components/ui/sheet'
import { clock, DAY, dayOf, fmt, relativeDate, shortDate } from '@/Components/Notifications/dates'
import type { NotificationDocument } from '@/types'

type DocumentProps = { docs: NotificationDocument[]; now: number; view: (doc: NotificationDocument) => void }

type DeadlineProps = DocumentProps & { lead: number; setLead: (days: number) => void }
function Week({ docs, now, lead, setLead, view }: DeadlineProps) {
  const inputId = useId()
  const [choice, setFilter] = useState<number | null>(null)
  const filter = choice !== null && choice >= dayOf(now) ? choice : null
  const days = Array.from({ length: 7 }, (_, i) => dayOf(now) + i * DAY)
  const due = docs.flatMap(doc => {
    const at = doc.due_at ? Date.parse(doc.due_at) : null
    return at !== null && at >= now && at < days[6] + DAY ? [{ doc, at }] : []
  }).sort((a, b) => a.at - b.at)
  const visible = due.filter(({ at }) => filter === null || dayOf(at) === filter)
  return <>
    <div className="nt-calendar">
      <div className="nt-range">
        <span>{shortDate(days[0])} – {shortDate(days[6])}</span>
        {filter !== null ? <Button data-slot="button" variant="link" onClick={() => setFilter(null)}>Show all</Button> :
          <span>Next 7 days</span>}
      </div>
      <div className="nt-dates" role="group" aria-label="Filter upcoming deadlines by date">
        {days.map(day => {
          const count = due.filter(({ at }) => dayOf(at) === day).length
          return <Button data-slot="button" key={day} variant="ghost" aria-pressed={filter === day}
            aria-current={day === days[0] ? 'date' : undefined}
            aria-label={shortDate(day) + ', ' + count + (count === 1 ? ' deadline' : ' deadlines')}
            onClick={() => setFilter(filter === day ? null : day)}>
            <span>{fmt(day, { weekday: 'short' })}</span>
            <strong>{fmt(day, { day: 'numeric' })}</strong>
            <span className="nt-marker">{count > 0 && <i />}</span>
          </Button>
        })}
      </div>
    </div>
    <ul className="nt-due-list">{visible.map(({ doc, at }) =>
      <li key={doc.id + '-' + doc.deadline_kind + '-' + doc.due_at}>
        <Button data-slot="button" className="nt-due" variant="ghost" onClick={() => view(doc)}>
          <span className={at < days[2] ? 'nt-urgent' : ''}>
            <strong>{relativeDate(at, now)}</strong>
            <time>{clock(at)}</time>
          </span>
          <b>{doc.purpose}</b>
          <small>{doc.ref}{doc.deadline_kind && doc.deadline_kind !== 'step' && ' · ' + doc.step}</small>
        </Button>
      </li>)}
    </ul>
    {!visible.length && <div className="nt-no-dates" role="status">
      {filter === null ? 'No deadlines in the next 7 days.' : 'Nothing due on ' + shortDate(filter) + '.'}
    </div>}
    <div className="nt-lead">
      <label htmlFor={inputId}>Remind me</label>
      <Select value={String(lead)} onValueChange={value => setLead(Number(value))}>
        <SelectTrigger data-slot="select-trigger" id={inputId} aria-label="Remind me"><SelectValue /></SelectTrigger>
        <SelectContent position="popper" className="op-live-overlay nt-lead-options">
          {[1, 2, 3].map(n => <SelectItem key={n} value={String(n)}>{n} business {n === 1 ? 'day' : 'days'} before</SelectItem>)}
        </SelectContent>
      </Select>
    </div>
  </>
}

export function DeadlinePanel(props: DeadlineProps) {
  return <aside aria-label="Workflow deadlines" className="nt-panel nt-aside">
    <h2>Workflow deadlines</h2><Week {...props} />
  </aside>
}

export function DeadlineSheet(props: DeadlineProps) {
  const [open, setOpen] = useState(false)
  return <Sheet open={open} onOpenChange={setOpen}>
    <SheetTrigger asChild>
      <Button data-slot="button" variant="outline" className="nt-small-calendar" aria-label="Workflow deadlines"><CalendarDays /><span>Deadlines</span></Button>
    </SheetTrigger>
    <SheetContent className="op-live-overlay nt-drawer" overlayClassName="op-modal-overlay">
      <SheetHeader data-slot="sheet-header"><SheetTitle data-slot="sheet-title">Workflow deadlines</SheetTitle>
        <SheetDescription className="sr-only">Upcoming steps at your office and personal reminder timing.</SheetDescription>
      </SheetHeader>
      <Week {...props} view={doc => { setOpen(false); props.view(doc) }} />
    </SheetContent>
  </Sheet>
}
