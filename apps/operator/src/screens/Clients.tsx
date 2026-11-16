import { Alert, Badge, Button, Field, SegmentedControl, useClasses, type Tone } from '@logicweft/wc-ops-core-ui/components';
import { Balances, Flags, type Balance, type Flag } from '../extensions';
import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { Slot } from '../addons/Slot';
import { api } from '../api';
import { t, type Config } from '../config';

export interface ClientRow {
  id: number;
  name: string;
  phone: string;
  email: string;
  allergies: boolean;
}
export interface Note {
  id: number;
  kind: string;
  body: string;
  visibility: string;
  date: string;
  author: string;
}
export interface Visit {
  id: number;
  date: string;
  time: string;
  status: string;
  services: string[];
  staff: string;
  total: string;
  retail: string[];
}
export interface Card {
  id: number;
  name: string;
  phone: string;
  email: string;
  since: string;
  visits: number;
  noShows: number;
  /** "YYYY-MM-DD", "MM-DD" when the year is unknown, or "". */
  birthday: string;
  birthdayText: string;
  allergies: string;
  banner: boolean;
  preferences: { staffId: number | null; staffName: string; tags: string[] };
  staff: { id: number; name: string }[];
  forms: { name: string; status: string; signed: boolean }[];
  /** Add-on tabs (`logicweft_salon/client/tabs`), whose panels fill `client.tabs`. */
  tabs?: { id: string; label: string; count?: number | null }[];
  flags?: Flag[];
  balances?: Balance[];
  history: Visit[];
  formulas: Note[];
  notes: Note[];
}

const fill = (text: string, ...values: (string | number)[]) => {
  let i = 0;
  return text.replace(/%(\d)\$[sd]|%[sd]/g, (match, n?: string) => String(values[n ? Number(n) - 1 : i++] ?? match));
};

const statusBadge: Record<string, { tone: Tone; key: string }> = {
  requested: { tone: 'info', key: 'stRequested' },
  confirmed: { tone: 'info', key: 'colConfirmed' },
  reminded: { tone: 'info', key: 'stReminded' },
  arrived: { tone: 'success', key: 'stArrived' },
  in_chair: { tone: 'warn', key: 'mInChair' },
  finished: { tone: 'success', key: 'stFinished' },
  paid: { tone: 'success', key: 'stPaid' },
  closed: { tone: 'neutral', key: 'stClosed' },
  cancelled: { tone: 'neutral', key: 'stCancelled' },
  no_show: { tone: 'danger', key: 'stNoShow' },
  rescheduled: { tone: 'neutral', key: 'stRescheduled' },
};

const clientFromUrl = () => Number(new URLSearchParams(window.location.search).get('client')) || null;

/**
 * Clients (plan C7, ADR-032, design Client-Card): search by phone, name or email, then the card with allergy
 * banner, preferences, forms on file and Visits, Formulas and Notes tabs. Formulas are free text in Free.
 */
export function Clients({ config }: { config: Config }) {
  const [open, setOpen] = useState<number | null>(clientFromUrl);

  useEffect(() => {
    const onPop = () => setOpen(clientFromUrl());
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, []);

  const go = (id: number | null) => {
    const url = new URL(window.location.href);
    if (id) url.searchParams.set('client', String(id));
    else url.searchParams.delete('client');
    window.history.pushState(null, '', url.toString());
    setOpen(id);
  };

  return open ? <ClientCard config={config} id={open} onBack={() => go(null)} /> : <ClientSearch config={config} onOpen={go} />;
}

function ClientSearch({ config, onOpen }: { config: Config; onOpen: (id: number) => void }) {
  const cx = useClasses();
  const [search, setSearch] = useState('');
  const [rows, setRows] = useState<ClientRow[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (search.trim().length < 2) {
      setRows(null);
      return;
    }
    const timer = window.setTimeout(() => {
      api<{ clients: ClientRow[] }>(config, `logicweft-salon/v1/clients?search=${encodeURIComponent(search.trim())}`)
        .then((r) => {
          setRows(r?.clients ?? []);
          setError(null);
        })
        .catch((e: unknown) => setError(e instanceof Error ? e.message : String(e)));
    }, 250);
    return () => window.clearTimeout(timer);
  }, [config, search]);

  return (
    <section className="lws-op-screen lws-clients" aria-labelledby="lws-clients-title">
      <h1 id="lws-clients-title" className="lws-display lws-op-title">
        {t(config, 'cTitle')}
      </h1>
      <Field label={t(config, 'cSearch')} hint={t(config, 'cSearchHint')}>
        <input className={cx('input')} type="search" value={search} autoFocus onChange={(e) => setSearch(e.target.value)} />
      </Field>
      {error && <Alert tone="danger" title={error} />}
      {rows !== null &&
        (rows.length === 0 ? (
          <p className="lws-muted">{t(config, 'cNoResults')}</p>
        ) : (
          <ul className="lws-clients-list">
            {rows.map((row) => (
              <li key={row.id}>
                <a
                  className="lws-clients-row"
                  href={`?client=${row.id}`}
                  onClick={(e) => {
                    e.preventDefault();
                    onOpen(row.id);
                  }}
                >
                  <span className="lws-clients-name">{row.name || row.phone}</span>
                  <span className="lws-muted">{[row.phone, row.email].filter(Boolean).join(' · ')}</span>
                  {row.allergies && <Badge tone="danger">{t(config, 'cAllergyFlag')}</Badge>}
                </a>
              </li>
            ))}
          </ul>
        ))}
    </section>
  );
}

/** `visits`, `formulas`, `notes`, or `x-<id>` for an add-on tab. */
type Tab = string;

function ClientCard({ config, id, onBack }: { config: Config; id: number; onBack: () => void }) {
  const [card, setCard] = useState<Card | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ tone: 'info' | 'danger'; text: string } | null>(null);
  const [tab, setTab] = useState<Tab>('visits');
  const [editing, setEditing] = useState(false);

  const load = useCallback(async () => {
    try {
      const next = await api<Card>(config, `logicweft-salon/v1/clients/${id}`);
      if (next) setCard(next);
      setError(null);
    } catch (e) {
      setError(e instanceof Error ? e.message : String(e));
    }
  }, [config, id]);

  useEffect(() => {
    void load();
  }, [load]);

  const reload = () => void load();

  const save = async (path: string, body: Record<string, unknown>): Promise<boolean> => {
    setNotice(null);
    try {
      const next = await api<Card>(config, path, { method: 'POST', body });
      if (next) setCard(next);
      setNotice({ tone: 'info', text: t(config, 'cSaved') });
      return true;
    } catch (e) {
      setNotice({ tone: 'danger', text: `${t(config, 'cFailed')}: ${e instanceof Error ? e.message : String(e)}` });
      return false;
    }
  };

  const back = (
    <Button variant="secondary" size="staff" onClick={onBack}>
      {t(config, 'cBack')}
    </Button>
  );

  if (!card) {
    return (
      <section className="lws-op-screen lws-client" aria-busy={!error}>
        {back}
        {error ? (
          <Alert
            tone="danger"
            title={t(config, 'cLoadError')}
            description={error}
            actions={
              <Button size="staff" onClick={() => void load()}>
                {t(config, 'retry')}
              </Button>
            }
          />
        ) : (
          <p className="lws-muted">{t(config, 'cLoading')}</p>
        )}
      </section>
    );
  }

  const meta = [
    card.phone,
    card.email,
    card.since ? fill(t(config, 'cSince'), card.since) : '',
    fill(t(config, 'cVisitsCount'), card.visits),
    card.noShows > 0 ? fill(t(config, 'cNoShows'), card.noShows) : '',
  ].filter(Boolean);

  return (
    <section className="lws-op-screen lws-client" aria-labelledby="lws-client-name">
      <header className="lws-client-head">
        {back}
        <div>
          <h1 id="lws-client-name" className="lws-display lws-op-title">
            {card.name || card.phone}
          </h1>
          <p className="lws-muted">{meta.join(' · ')}</p>
          <Flags flags={card.flags} />
        </div>
      </header>
      {card.banner && (
        <p className="lws-client-allergy" role="alert">
          {fill(t(config, 'mAllergy'), card.allergies)}
        </p>
      )}
      {notice && <Alert tone={notice.tone} title={notice.text} />}

      <div className="lws-client-grid">
        <aside className="lws-client-side">
          {editing ? (
            <PreferencesForm
              config={config}
              card={card}
              onCancel={() => setEditing(false)}
              onSave={async (body) => {
                if (await save(`logicweft-salon/v1/clients/${card.id}`, body)) setEditing(false);
              }}
            />
          ) : (
            <section className="lws-client-panel" aria-labelledby="lws-client-prefs">
              <div className="lws-client-panel-head">
                <h2 id="lws-client-prefs" className="lws-client-h">
                  {t(config, 'cPreferences')}
                </h2>
                <Button variant="secondary" size="staff" onClick={() => setEditing(true)}>
                  {t(config, 'cEdit')}
                </Button>
              </div>
              <dl className="lws-client-dl">
                <dt>{t(config, 'cStylistPref')}</dt>
                <dd>{card.preferences.staffName || t(config, 'cNoPreference')}</dd>
                <dt>{t(config, 'cBirthday')}</dt>
                <dd>{card.birthdayText || t(config, 'cNoBirthday')}</dd>
              </dl>
              <div className="lws-client-block">
                <h3 className="lws-client-label">{t(config, 'cAllergies')}</h3>
                <p>{card.allergies || t(config, 'cNone')}</p>
              </div>
              {card.preferences.tags.length > 0 && (
                <ul className="lws-client-tags" aria-label={t(config, 'cTags')}>
                  {card.preferences.tags.map((tag) => (
                    <li key={tag}>
                      <Badge tone="neutral">{tag}</Badge>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          )}
          <Balances config={config} balances={card.balances} />
          {card.forms.length > 0 && (
            <section className="lws-client-panel" aria-labelledby="lws-client-forms">
              <h2 id="lws-client-forms" className="lws-client-h">
                {t(config, 'cForms')}
              </h2>
              <dl className="lws-client-dl">
                {card.forms.map((form) => (
                  <div key={form.name} className="lws-client-dl-row">
                    <dt>{form.name}</dt>
                    <dd data-signed={form.signed ? 'true' : 'false'}>{form.status}</dd>
                  </div>
                ))}
              </dl>
            </section>
          )}
          <Slot name="client.panels" props={{ config, card, reload }} />
        </aside>

        <div className="lws-client-panel lws-client-main">
          <SegmentedControl
            label={card.name}
            value={tab}
            onChange={(next) => setTab(next as Tab)}
            items={[
              { id: 'visits', label: t(config, 'cTabVisits'), count: card.history.length },
              { id: 'formulas', label: t(config, 'cTabFormulas'), count: card.formulas.length },
              { id: 'notes', label: t(config, 'cTabNotes'), count: card.notes.length },
              ...(card.tabs ?? []).map((extra) => ({ id: `x-${extra.id}`, label: extra.label, count: extra.count ?? undefined })),
            ]}
          />
          {tab === 'visits' && <Visits config={config} visits={card.history} />}
          {tab === 'formulas' && (
            <NoteList
              config={config}
              title={t(config, 'cFormulasTitle')}
              empty={t(config, 'cNoFormulas')}
              add={t(config, 'cAddFormula')}
              label={t(config, 'cFormulaLabel')}
              notes={card.formulas}
              onAdd={(body) => save(`logicweft-salon/v1/clients/${card.id}/notes`, { body, kind: 'formula' })}
              list={(free) => <Slot name="client.formulas" props={{ config, card, reload }} fallback={free} />}
            />
          )}
          {tab === 'notes' && (
            <NoteList
              config={config}
              title={t(config, 'cTabNotes')}
              empty={t(config, 'cNoNotes')}
              add={t(config, 'cAddNote')}
              label={t(config, 'cNoteLabel')}
              notes={card.notes}
              withVisibility
              onAdd={(body, visibility) => save(`logicweft-salon/v1/clients/${card.id}/notes`, { body, kind: 'note', visibility })}
            />
          )}
          {tab.startsWith('x-') && <Slot name="client.tabs" props={{ config, card, tab: tab.slice(2), reload }} />}
        </div>
      </div>
    </section>
  );
}

function Visits({ config, visits }: { config: Config; visits: Visit[] }) {
  if (visits.length === 0) return <p className="lws-muted">{t(config, 'cNoVisits')}</p>;
  return (
    <ul className="lws-client-visits">
      {visits.map((visit) => {
        const badge = statusBadge[visit.status];
        return (
          <li key={visit.id} className="lws-client-visit">
            <span className="lws-client-visit-date">
              {visit.date}
              <span className="lws-muted"> {visit.time}</span>
            </span>
            <span className="lws-client-visit-what">
              <span>{visit.services.join(', ')}</span>
              <span className="lws-muted">
                {[visit.staff, visit.retail.length > 0 ? `${t(config, 'cBought')}: ${visit.retail.join(', ')}` : ''].filter(Boolean).join(' · ')}
              </span>
            </span>
            <span className="lws-client-visit-total">{visit.total}</span>
            {badge && <Badge tone={badge.tone}>{t(config, badge.key)}</Badge>}
          </li>
        );
      })}
    </ul>
  );
}

function NoteList({
  config,
  title,
  empty,
  add,
  label,
  notes,
  withVisibility = false,
  onAdd,
  list,
}: {
  config: Config;
  title: string;
  empty: string;
  add: string;
  label: string;
  notes: Note[];
  withVisibility?: boolean;
  onAdd: (body: string, visibility: string) => Promise<boolean>;
  /** Draws the list instead, given Free's own (an add-on's fill, ADR-075). */
  list?: (free: ReactNode) => ReactNode;
}) {
  const cx = useClasses();
  const [writing, setWriting] = useState(false);
  const [body, setBody] = useState('');
  const [visibility, setVisibility] = useState('staff');
  const [saving, setSaving] = useState(false);

  const submit = async () => {
    setSaving(true);
    if (await onAdd(body.trim(), visibility)) {
      setBody('');
      setWriting(false);
    }
    setSaving(false);
  };

  const freeList = notes.length === 0 ? (
        <p className="lws-muted">{empty}</p>
      ) : (
        <ul className="lws-client-note-list">
          {notes.map((note) => (
            <li key={note.id} className="lws-client-note">
              <p className="lws-client-note-head">
                {[note.date, note.author, withVisibility && note.visibility === 'client' ? t(config, 'cClientVisible') : ''].filter(Boolean).join(' · ')}
              </p>
              <p className="lws-client-note-body">{note.body}</p>
            </li>
          ))}
        </ul>
      );

  return (
    <section className="lws-client-notes" aria-label={title}>
      <div className="lws-client-panel-head">
        <h2 className="lws-client-h">{title}</h2>
        {!writing && (
          <Button variant="secondary" size="staff" onClick={() => setWriting(true)}>
            {add}
          </Button>
        )}
      </div>
      {writing && (
        <form
          className="lws-client-form"
          onSubmit={(e) => {
            e.preventDefault();
            void submit();
          }}
        >
          <Field label={label}>
            <textarea className={cx('input')} rows={3} maxLength={2000} value={body} required onChange={(e) => setBody(e.target.value)} />
          </Field>
          {withVisibility && (
            <Field label={t(config, 'cVisibility')}>
              <select className={cx('input')} value={visibility} onChange={(e) => setVisibility(e.target.value)}>
                <option value="staff">{t(config, 'cStaffOnly')}</option>
                <option value="client">{t(config, 'cClientVisible')}</option>
              </select>
            </Field>
          )}
          <div className="lws-client-actions">
            <Button variant="secondary" size="staff" type="button" onClick={() => setWriting(false)}>
              {t(config, 'cCancel')}
            </Button>
            <Button size="staff" type="submit" disabled={saving || body.trim() === ''}>
              {t(config, 'cSave')}
            </Button>
          </div>
        </form>
      )}
      {list ? list(freeList) : freeList}
    </section>
  );
}

function PreferencesForm({
  config,
  card,
  onCancel,
  onSave,
}: {
  config: Config;
  card: Card;
  onCancel: () => void;
  onSave: (body: Record<string, unknown>) => Promise<void>;
}) {
  const cx = useClasses();
  const [staff, setStaff] = useState(String(card.preferences.staffId ?? 0));
  const [allergies, setAllergies] = useState(card.allergies);
  const [tags, setTags] = useState(card.preferences.tags.join(', '));
  const parts = card.birthday.split('-');
  const [year, setYear] = useState(parts.length === 3 ? (parts[0] ?? '') : '');
  const [month, setMonth] = useState(parts.length >= 2 ? String(Number(parts[parts.length - 2])) : '');
  const [day, setDay] = useState(parts.length >= 2 ? String(Number(parts[parts.length - 1])) : '');
  const [saving, setSaving] = useState(false);
  const pad = (n: string) => n.padStart(2, '0');
  // Day and month make a birthday; the year is optional ("MM-DD" without it).
  const birthday = day && month ? (year.trim() ? `${year.trim()}-${pad(month)}-${pad(day)}` : `${pad(month)}-${pad(day)}`) : '';
  const monthNames = Array.from({ length: 12 }, (_, i) => new Intl.DateTimeFormat(config.locale.replace('_', '-'), { month: 'long', timeZone: 'UTC' }).format(new Date(Date.UTC(2004, i, 1))));

  return (
    <form
      className="lws-client-panel lws-client-form"
      aria-label={t(config, 'cPreferences')}
      onSubmit={(e) => {
        e.preventDefault();
        setSaving(true);
        void onSave({
          preferred_staff: Number(staff),
          birthday,
          allergies,
          tags: tags
            .split(',')
            .map((tag) => tag.trim())
            .filter(Boolean),
        }).finally(() => setSaving(false));
      }}
    >
      <Field label={t(config, 'cStylistPref')}>
        <select className={cx('input')} value={staff} onChange={(e) => setStaff(e.target.value)}>
          <option value="0">{t(config, 'cNoPreference')}</option>
          {card.staff.map((s) => (
            <option key={s.id} value={String(s.id)}>
              {s.name}
            </option>
          ))}
        </select>
      </Field>
      <fieldset className="lws-client-birthday">
        <legend className="lws-client-label">{t(config, 'cBirthday')}</legend>
        <Field label={t(config, 'cBirthdayDay')}>
          <select className={cx('input')} value={day} onChange={(e) => setDay(e.target.value)}>
            <option value="">–</option>
            {Array.from({ length: 31 }, (_, i) => (
              <option key={i + 1} value={String(i + 1)}>
                {i + 1}
              </option>
            ))}
          </select>
        </Field>
        <Field label={t(config, 'cBirthdayMonth')}>
          <select className={cx('input')} value={month} onChange={(e) => setMonth(e.target.value)}>
            <option value="">–</option>
            {monthNames.map((name, i) => (
              <option key={name} value={String(i + 1)}>
                {name}
              </option>
            ))}
          </select>
        </Field>
        <Field label={t(config, 'cBirthdayYear')}>
          <input className={cx('input')} inputMode="numeric" maxLength={4} value={year} onChange={(e) => setYear(e.target.value.replace(/\D/g, ''))} />
        </Field>
      </fieldset>
      <Field label={t(config, 'cAllergies')}>
        <textarea className={cx('input')} rows={3} maxLength={1000} value={allergies} onChange={(e) => setAllergies(e.target.value)} />
      </Field>
      <Field label={t(config, 'cTags')} hint={t(config, 'cTagsHint')}>
        <input className={cx('input')} value={tags} onChange={(e) => setTags(e.target.value)} />
      </Field>
      <div className="lws-client-actions">
        <Button variant="secondary" size="staff" type="button" onClick={onCancel}>
          {t(config, 'cCancel')}
        </Button>
        <Button size="staff" type="submit" disabled={saving}>
          {t(config, 'cSave')}
        </Button>
      </div>
    </form>
  );
}
