import { language, locale, t } from './i18n';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
  QueryClient,
  QueryClientProvider,
  useInfiniteQuery,
  useQuery,
  useQueryClient,
} from '@tanstack/react-query';
import type { SplitProExport } from './excelExport';
import './style.css';
import { splitHttpLinks } from './linkifyText';
import { maximumUsefulSettlementAmount, simplifyGroupBalances } from './simplifyBalances';
import {
  type ExpenseSplitType,
  amountInput,
  buildExpenseParticipantBalances,
  calculateExpenseShares,
  parseAmount,
  seedSplitValues,
  splitPayerAmountEvenly,
} from './splitCalculations';

const shareSplitIcon = (
  <svg
    width="20"
    height="20"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    strokeWidth="2"
    strokeLinecap="round"
    strokeLinejoin="round"
  >
    <path d="M10 3.2a9 9 0 1 0 10.8 10.8H10Z" />
    <path d="M14 3.3V10h6.7A9 9 0 0 0 14 3.3Z" />
  </svg>
);

function nextRecurrenceDate(value: string, interval: string) {
  if (!value) {
    return '';
  }
  const date = new Date(`${value}T00:00:00Z`);
  if (interval === 'DAILY' || interval === 'WEEKLY') {
    date.setUTCDate(date.getUTCDate() + (interval === 'DAILY' ? 1 : 7));
  } else {
    const day = date.getUTCDate();
    date.setUTCDate(1);
    date.setUTCMonth(date.getUTCMonth() + (interval === 'YEARLY' ? 12 : 1));
    const lastDay = new Date(date);
    lastDay.setUTCMonth(lastDay.getUTCMonth() + 1, 0);
    date.setUTCDate(Math.min(day, lastDay.getUTCDate()));
  }
  return date.toISOString().slice(0, 10);
}

function isDecimalInput(value: string) {
  return /^\d*(?:[,.]\d{0,2})?$/.test(value);
}

function automaticGroupAvatar(name: string) {
  const words = (name.normalize().match(/[\p{L}\p{N}]+/gu) ?? [])
    .map((word) => word.replace(/[^\p{L}]/gu, ''))
    .filter(Boolean);
  const letters =
    words.length > 1 ? words.map((word) => Array.from(word)[0]).join('') : (words[0] ?? '');
  return Array.from(letters.toUpperCase()).slice(0, 3).join('') || '–';
}

interface Group {
  id: number;
  name: string;
  default_currency: string | null;
  avatar_text: string | null;
  archived_at: string | null;
  can_manage: boolean;
  is_fallback: boolean;
  has_expenses: boolean;
  is_last_expense_group: boolean;
  default_split: {
    split_type: 'EQUAL' | 'PERCENTAGE' | 'SHARE';
    shares: Record<string, string>;
  } | null;
}

interface Member {
  id: number;
  display_name: string;
  can_remove?: boolean;
}

interface Expense {
  mirror_payment?: { id: string; group_id: number } | null;
  id: string;
  name: string;
  group_id: string;
  paid_by: string;
  amount: string;
  currency: string;
  has_receipt?: boolean;
  original_amount: string | null;
  original_currency: string | null;
  exchange_rate: string | null;
  exchange_rate_date: string | null;
  expense_date: string;
  split_type: string;
  repeat_interval: string | null;
  next_repeat: string | null;
  recurring_id: string | null;
  series_active?: boolean;
  payers: ExpenseParticipant[];
  participants: ExpenseParticipant[];
}

interface AuditEvent {
  id: number;
  expense_id: string | null;
  expense_group_id: number | null;
  actor_name: string;
  action: string;
  summary: string;
  details: Record<string, unknown>;
  comment: string | null;
  created_at: string;
}

interface ExpenseParticipant {
  display_name?: string | null;
  user_id: string;
  amount: string;
}

interface ExchangeRates {
  date: string;
  base_currency: 'EUR';
  rates: Record<string, string>;
}

interface Balance {
  user_id: string;
  friend_id: string;
  currency: string;
  amount: string;
}

interface MyGroupBalance {
  group_id: number;
  currency: string;
  amount: string;
}

type PersonalBalanceMetric = 'Gesamtbilanz' | 'Du schuldest' | 'Du bekommst';

interface PersonalBalanceDetail {
  group_id: number;
  group_name: string;
  person_id: number;
  person_name: string;
  currency: string;
  amount: string;
  direction: 'owe' | 'receive';
}

interface Attachment {
  id: number;
  expense_id: string;
  original_name: string;
  mime_type: string;
  file_size: number;
  download_url: string;
}

interface GlobalBooking {
  id: string;
  group_ids: number[];
  created_at: string;
  expense_date: string;
  name: string;
  amount: string | null;
  currency: string;
  has_receipt?: boolean;
  is_transfer: boolean;
  split_type: string;
}

interface GlobalAuditEvent extends AuditEvent {
  group_id: number;
}

interface ActivityPage<T> {
  items: T[];
  next_offset: number | null;
}

interface Comment {
  id: number;
  expense_id: string;
  author_name: string;
  body: string;
  created_at: string;
}

interface ImportResult {
  groups: number;
  placeholder_groups: number;
  people: number;
  wordpress_users_created: number;
  expenses: number;
  skipped_expenses: number;
  recurring_expenses_pending: number;
  balance_adjustments: number;
}

interface ImportPreviewPerson {
  id: string;
  name: string;
  email: string;
  name_missing: boolean;
  group_ids: string[];
  wordpress_user_id: number | null;
  mapping_source: 'saved' | 'owner' | 'email' | 'none';
}

interface ImportWordPressUser {
  id: number;
  login: string;
  email: string;
  display_name: string;
}

interface ImportPreview {
  people: ImportPreviewPerson[];
  wordpress_users: ImportWordPressUser[];
  groups: ImportPreviewGroup[];
}

interface ImportPreviewGroup {
  id: string;
  name: string;
  expense_count: number;
  settlement_status: 'settled' | 'open' | 'unknown';
  balance_audit: {
    source_known: boolean;
    matches: boolean | null;
    members: {
      id: string;
      name: string;
      source_balances: { currency: string; amount: string }[];
      import_balances: { currency: string; amount: string }[];
    }[];
    unknown_participant_ids: string[];
    unmapped_participant_ids: string[];
    skipped_expenses: number;
    opening_balance_transfer_count: number;
    opening_balance_transfer_totals: Record<string, string>;
    opening_balance_snapshot_valid: boolean;
  };
}

const EMPTY_MEMBERS: Member[] = [];
const EMPTY_EXPENSES: Expense[] = [];
const EMPTY_BALANCES: Balance[] = [];
const EMPTY_GROUPS: Group[] = [];
const EMPTY_ATTACHMENTS: Attachment[] = [];
const EMPTY_COMMENTS: Comment[] = [];

declare global {
  interface Window {
    splitproConfig: {
      restUrl: string;
      nonce: string;
      loginUrl: string;
      appUrl: string;
      accountUrl: string;
      canImport: boolean;
      canInviteNewMembers: boolean;
      currentUserId: number;
    };
  }
}

async function api<T>(path: string, init?: RequestInit): Promise<T> {
  const headers = new Headers(init?.headers);
  headers.set('X-SplitPro-Language', language);
  if (!(init?.body instanceof FormData)) {
    headers.set('Content-Type', 'application/json');
  }
  headers.set('X-WP-Nonce', window.splitproConfig.nonce);
  const response = await fetch(`${window.splitproConfig.restUrl}${path}`, {
    ...init,
    credentials: 'same-origin',
    headers,
  });
  const body: unknown = await response.json();
  if (!response.ok) {
    const message =
      body && typeof body === 'object' && 'message' in body && typeof body.message === 'string'
        ? body.message
        : t('Die Anfrage ist fehlgeschlagen.');
    throw Object.assign(new Error(message), { status: response.status });
  }
  // Endpoint DTOs are kept in the typed call sites below.
  // oxlint-disable-next-line typescript/no-unsafe-type-assertion
  return body as T;
}

interface ExpenseEditLock {
  path: string;
  token: string;
}

function releaseExpenseLock(lock: ExpenseEditLock) {
  void api(lock.path, {
    method: 'DELETE',
    headers: { 'X-SplitPro-Edit-Lock': lock.token },
    keepalive: true,
  }).catch(() => {
    // The server expires abandoned locks.
  });
}

function apiPathWithQuery(path: string, values: Record<string, string>): string {
  const separator = window.splitproConfig.restUrl.includes('?') ? '&' : '?';
  return path + separator + new URLSearchParams(values).toString();
}

function errorStatus(error: unknown): number | undefined {
  return error instanceof Error ? (error as Error & { status?: number }).status : undefined;
}

function showIosHomeScreenInstallHint(): boolean {
  const isAppleMobile =
    /iPhone|iPad|iPod/.test(navigator.userAgent) ||
    ('MacIntel' === navigator.platform && navigator.maxTouchPoints > 1);
  const isStandalone =
    window.matchMedia('(display-mode: standalone)').matches ||
    (navigator as Navigator & { standalone?: boolean }).standalone === true;
  return isAppleMobile && !isStandalone;
}

type ColorTheme = 'system' | 'light' | 'dark';

function readColorThemePreference(): ColorTheme {
  try {
    const preference = window.localStorage.getItem('splitpro-color-theme');
    return preference === 'light' || preference === 'dark' ? preference : 'system';
  } catch {
    return 'system';
  }
}

const decimalSeparator =
  new Intl.NumberFormat(locale).formatToParts(1.1).find((part) => part.type === 'decimal')?.value ??
  ',';

function todayForDateInput() {
  return new Date().toLocaleDateString('sv-SE');
}

function money(amount: string | number | bigint, currency: string): string {
  const cents = BigInt(amount);
  const sign = cents < 0n ? '-' : '';
  const absolute = cents < 0n ? -cents : cents;
  const major = absolute / 100n;
  const minor = String(absolute % 100n).padStart(2, '0');
  const formattedAmount = `${sign}${major.toLocaleString(locale)}${decimalSeparator}${minor}`;
  if (!currency) {
    return formattedAmount;
  }
  if (currency === '%') {
    return `${formattedAmount} %`;
  }
  try {
    const symbol = new Intl.NumberFormat(locale, {
      style: 'currency',
      currency,
      currencyDisplay: 'narrowSymbol',
    })
      .formatToParts(0)
      .find((part) => part.type === 'currency')?.value;
    return `${formattedAmount} ${symbol || currency}`;
  } catch {
    return `${formattedAmount} ${currency}`;
  }
}

function expenseParticipantName(
  participant: ExpenseParticipant | undefined,
  memberNames: Map<number, string>,
): string {
  return (
    memberNames.get(Number(participant?.user_id)) || participant?.display_name || t('Mitglied')
  );
}

function expensePersonalSummary(
  expense: Expense,
  currentUserId: number,
  memberNames: Map<number, string>,
): {
  payerLabel: string;
  compactPayerLabel: string;
  relationLabel: string | null;
  relationAmount: bigint;
  relationTone: string;
} {
  const payers = expense.payers ?? [{ user_id: expense.paid_by, amount: expense.amount }];
  const ownPayer = payers.find((payer) => Number(payer.user_id) === currentUserId);
  const payerLabel =
    payers.length === 1
      ? Number(payers[0]?.user_id) === currentUserId
        ? t('Du zahlst')
        : t('{0} zahlt', expenseParticipantName(payers[0], memberNames))
      : ownPayer
        ? t(
            'Du + {0} {1}',
            payers.length - 1,
            payers.length === 2 ? t('Person zahlt') : t('Personen zahlen'),
          )
        : t('{0} Personen zahlen', payers.length);

  const payerNames =
    payers.length === 1
      ? ownPayer
        ? t('Du')
        : expenseParticipantName(payers[0], memberNames)
      : ownPayer
        ? t('Du + {0}', payers.length - 1)
        : t('{0} Personen', payers.length);
  const compactPayerLabel = t('{0} · bezahlt', payerNames);

  if (expense.split_type === 'SETTLEMENT') {
    const recipients = expense.participants
      .filter((participant) => BigInt(participant.amount) < 0n)
      .map((participant) => {
        const recipientId = Number(participant.user_id);
        return recipientId === currentUserId
          ? t('dich')
          : expenseParticipantName(participant, memberNames);
      });
    const recipientLabel = recipients.join(', ');
    return {
      payerLabel: recipientLabel ? t('{0} an {1}', payerLabel, recipientLabel) : payerLabel,
      compactPayerLabel: recipientLabel ? `${payerNames} → ${recipientLabel}` : compactPayerLabel,
      relationLabel: null,
      relationAmount: 0n,
      relationTone: '',
    };
  }

  const ownNet = BigInt(
    expense.participants?.find((participant) => Number(participant.user_id) === currentUserId)
      ?.amount ?? '0',
  );
  if (ownNet === 0n) {
    return {
      payerLabel,
      compactPayerLabel,
      relationLabel: null,
      relationAmount: 0n,
      relationTone: '',
    };
  }
  const counterparties = (expense.participants ?? []).filter((participant) => {
    if (Number(participant.user_id) === currentUserId) {
      return false;
    }
    const net = BigInt(participant.amount);
    return ownNet > 0n ? net < 0n : net > 0n;
  });
  const relationLabel =
    ownNet > 0n
      ? counterparties.length === 1
        ? t('Du leihst {0}', expenseParticipantName(counterparties[0], memberNames))
        : t('Du leihst {0} Personen', counterparties.length)
      : counterparties.length === 1
        ? t('{0} leiht dir', expenseParticipantName(counterparties[0], memberNames))
        : t('{0} Personen leihen dir', counterparties.length);
  return {
    payerLabel,
    compactPayerLabel,
    relationLabel,
    relationAmount: ownNet > 0n ? ownNet : -ownNet,
    relationTone: ownNet > 0n ? 'balance-credit' : 'balance-debit',
  };
}

function recurrenceLabel(interval: string): string {
  const labels: Record<string, string> = {
    DAILY: t('täglich'),
    WEEKLY: t('wöchentlich'),
    MONTHLY: t('monatlich'),
    YEARLY: t('jährlich'),
  };
  return labels[interval] ?? interval.toLowerCase();
}

function displayExpenseName({ name, split_type }: Pick<Expense, 'name' | 'split_type'>): string {
  return /^payment$/i.test(name.trim())
    ? split_type === 'SETTLEMENT'
      ? t('Zahlung')
      : t('Ausgabe')
    : name;
}

function expenseDateLabel(value: string): string {
  const date = new Date(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString(locale);
}

function expenseDateParts(value: string): { day: string; month: string } {
  const date = new Date(value.includes('T') ? value : `${value.slice(0, 10)}T00:00:00Z`);
  if (Number.isNaN(date.getTime())) {
    return { day: value, month: '' };
  }
  const month = new Intl.DateTimeFormat(locale, { month: 'short', timeZone: 'UTC' })
    .format(date)
    .replace('.', '')
    .toLocaleUpperCase(locale);
  return {
    day: String(date.getUTCDate()).padStart(2, '0'),
    month,
  };
}

function expenseDayHeading(day: string, includeYear: boolean): string {
  const date = new Date(`${day}T00:00:00Z`);
  if (Number.isNaN(date.getTime())) {
    return day;
  }
  return new Intl.DateTimeFormat(locale, {
    day: 'numeric',
    month: 'long',
    year: includeYear ? 'numeric' : undefined,
    timeZone: 'UTC',
  }).format(date);
}

function auditDateLabel(value: string): string {
  const date = new Date(`${value.replace(' ', 'T')}Z`);
  return Number.isNaN(date.getTime())
    ? value
    : date.toLocaleString(locale, { dateStyle: 'medium', timeStyle: 'short' });
}

function auditSummary(summary: string): string {
  const separator = summary.indexOf(': ');
  if (separator < 0) {
    return t(summary);
  }
  const prefix = summary.slice(0, separator);
  const knownPrefixes = [
    'Zahlung erstellt',
    'Zahlung bearbeitet',
    'Zahlung gelöscht',
    'Ausgabe verschoben',
    'In Euro umgerechnet',
    'Gruppe bearbeitet',
    'Mitglied hinzugefügt',
    'Mitglied entfernt',
    'WordPress-Konto zugeordnet',
  ];
  return knownPrefixes.includes(prefix) ? `${t(prefix)}: ${summary.slice(separator + 2)}` : summary;
}

function auditChangeLines(event: AuditEvent, memberNames: Map<number, string>): string[] {
  const record = (value: unknown): Record<string, unknown> =>
    value && typeof value === 'object' && !Array.isArray(value)
      ? Object.fromEntries(Object.entries(value))
      : {};
  const before = record(event.details.before);
  const after = record(event.details.after);
  const fieldLabels: Record<string, string> = {
    name: t('Beschreibung'),
    amount: t('Betrag'),
    currency: t('Währung'),
    avatar_text: t('Gruppenkürzel'),
    paid_by: t('Hauptzahler'),
    split_type: t('Aufteilung'),
    expense_date: t('Datum'),
    repeat_interval: t('Wiederholung'),
    next_repeat: t('Nächste Zahlung'),
  };
  const isEmpty = (value: unknown) =>
    value == null || (typeof value === 'string' && ['', '-', '–', '—'].includes(value.trim()));
  // Compare calendar days for fields shown as dates. Stored timestamps may include a time.
  const calendarDay = (value: string) => /^\d{4}-\d{2}-\d{2}(?=$|[T ])/u.exec(value)?.[0];
  const defaultValues: Record<string, string> = { currency: 'EUR', split_type: 'EQUAL' };
  const splitLabels: Record<string, string> = {
    EQUAL: t('Gleichmäßig'),
    PERCENTAGE: t('Prozent'),
    SHARE: t('Anteile'),
    EXACT: t('Beträge'),
    SETTLEMENT: t('Ausgleich'),
  };
  return Object.entries(fieldLabels).flatMap(([field, label]) => {
    const oldValue = before[field];
    const newValue = after[field];
    const oldIsEmpty = isEmpty(oldValue);
    const newIsEmpty = isEmpty(newValue);
    if (
      JSON.stringify(oldValue) === JSON.stringify(newValue) ||
      (oldIsEmpty && (newIsEmpty || newValue === defaultValues[field])) ||
      (field === 'name' && oldIsEmpty && event.action === 'payment_created')
    ) {
      return [];
    }
    const format = (value: unknown, details: Record<string, unknown>) => {
      if ('amount' === field) {
        const currency = typeof details.currency === 'string' ? details.currency : 'EUR';
        const amount = typeof value === 'string' || typeof value === 'number' ? String(value) : '0';
        return money(amount, currency);
      }
      if ('paid_by' === field) {
        const userId = typeof value === 'string' || typeof value === 'number' ? Number(value) : NaN;
        const memberIdLabel =
          typeof value === 'string' || typeof value === 'number' ? String(value) : t('unbekannt');
        return memberNames.get(userId) ?? t('Mitglied {0}', memberIdLabel);
      }
      if ('split_type' === field && typeof value === 'string') {
        return splitLabels[value] ?? value;
      }
      if ('repeat_interval' === field) {
        return typeof value === 'string' ? recurrenceLabel(value) : '—';
      }
      if ('expense_date' === field || 'next_repeat' === field) {
        if (typeof value !== 'string') {
          return '—';
        }
        const day = calendarDay(value);
        return expenseDateLabel(day ? `${day}T00:00:00` : value);
      }
      return typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean'
        ? String(value)
        : JSON.stringify(value);
    };
    if (oldIsEmpty) {
      return [`${label}: ${format(newValue, after)}`];
    }
    if (newIsEmpty) {
      return [t('{0}: {1} → entfernt', label, format(oldValue, before))];
    }
    const oldLabel = format(oldValue, before);
    const newLabel = format(newValue, after);
    if (field === 'paid_by') {
      const oldId = Number(oldValue);
      const newId = Number(newValue);
      if (oldId === newId) {
        return [];
      }
      if (oldLabel === newLabel) {
        return [`${label}: ${oldLabel} (#${oldId}) → ${newLabel} (#${newId})`];
      }
    }
    return oldLabel === newLabel ? [] : [`${label}: ${oldLabel} → ${newLabel}`];
  });
}

function CommentText({ text }: { text: string }) {
  return splitHttpLinks(text).map((part, index) =>
    part.href ? (
      <a
        // oxlint-disable-next-line react/no-array-index-key -- Link slices are stateless and keyed by their position in this text.
        key={index}
        href={part.href}
        target="_blank"
        rel="noopener noreferrer"
        className="comment-link"
      >
        {part.text}
      </a>
    ) : (
      part.text
    ),
  );
}

const AuditLogList = ({
  events,
  loading,
  error,
  memberNames,
  renderContext,
  onOpenExpense,
}: {
  events: AuditEvent[];
  loading: boolean;
  error: boolean;
  memberNames: Map<number, string>;
  renderContext?: (event: AuditEvent) => React.ReactNode;
  onOpenExpense?: (groupId: number, expenseId: string) => void;
}) => {
  if (loading) {
    return <p role="status">{t('Änderungen werden geladen …')}</p>;
  }
  if (error) {
    return (
      <p className="error-text" role="alert">
        {t('Änderungen konnten nicht geladen werden.')}
      </p>
    );
  }
  if (events.length === 0) {
    return <p className="empty-state">{t('Noch keine Änderungen protokolliert.')}</p>;
  }
  return (
    <ol className="audit-log-list">
      {events.map((event) => (
        <li key={event.id}>
          <div className="audit-log-heading">
            <strong>
              {onOpenExpense && event.expense_group_id && event.expense_id ? (
                <button
                  className="audit-expense-link"
                  type="button"
                  onClick={() => {
                    if (event.expense_group_id && event.expense_id) {
                      onOpenExpense(event.expense_group_id, event.expense_id);
                    }
                  }}
                >
                  {auditSummary(event.summary)}
                </button>
              ) : (
                auditSummary(event.summary)
              )}
            </strong>
            <time dateTime={`${event.created_at.replace(' ', 'T')}Z`}>
              {auditDateLabel(event.created_at)}
            </time>
          </div>
          {renderContext?.(event)}
          <span>{event.actor_name}</span>
          {auditChangeLines(event, memberNames).map((line) => (
            <small key={line}>{line}</small>
          ))}
          {event.comment && (
            <p className="audit-log-comment">
              {t('Kommentar:')} <CommentText text={event.comment} />
            </p>
          )}
        </li>
      ))}
    </ol>
  );
};

const GlobalActivity = ({
  groups,
  onOpenGroup,
}: {
  groups: Group[];
  onOpenGroup: (groupId: number) => void;
}) => {
  const [view, setView] = useState<'payments' | 'log'>('payments');
  const bookings = useInfiniteQuery({
    queryKey: ['my', 'activity', 'payments'],
    queryFn: ({ pageParam }) =>
      api<ActivityPage<GlobalBooking>>(
        apiPathWithQuery('me/activity', { view: 'payments', offset: String(pageParam) }),
      ),
    initialPageParam: 0,
    getNextPageParam: (lastPage) => lastPage.next_offset ?? undefined,
    enabled: view === 'payments',
    refetchOnMount: 'always',
  });
  const log = useInfiniteQuery({
    queryKey: ['my', 'activity', 'log'],
    queryFn: ({ pageParam }) =>
      api<ActivityPage<GlobalAuditEvent>>(
        apiPathWithQuery('me/activity', { view: 'log', offset: String(pageParam) }),
      ),
    initialPageParam: 0,
    getNextPageParam: (lastPage) => lastPage.next_offset ?? undefined,
    enabled: view === 'log',
    refetchOnMount: 'always',
  });
  const query = view === 'payments' ? bookings : log;
  const paymentRows = bookings.data?.pages.flatMap((page) => page.items) ?? [];
  const auditRows = log.data?.pages.flatMap((page) => page.items) ?? [];
  const transfers = new Map<string, { event: AuditEvent; groups: GlobalAuditEvent[] }>();
  const contexts = new Map<number, number[]>();
  const mergedLog: AuditEvent[] = [];
  for (const event of auditRows) {
    const transferId = event.details.transfer_id;
    if (event.action === 'balance_transferred' && typeof transferId === 'string') {
      const transfer = transfers.get(transferId);
      if (transfer) {
        transfer.groups.push(event);
      } else {
        transfers.set(transferId, { event, groups: [event] });
        mergedLog.push(event);
      }
    } else {
      contexts.set(event.id, [event.group_id]);
      mergedLog.push(event);
    }
  }
  for (const transfer of transfers.values()) {
    const source = transfer.groups.find((event) => event.details.group_role === 'source');
    const target = transfer.groups.find((event) => event.details.group_role === 'target');
    contexts.set(
      transfer.event.id,
      [source?.group_id, target?.group_id].filter((id) => id !== undefined),
    );
  }
  const groupLinks = (ids: number[], isTransfer = false) => (
    <div className="activity-group-links">
      {ids.map((id, index) => {
        const group = groups.find((candidate) => candidate.id === id);
        return (
          group && (
            <span key={id}>
              {isTransfer && index > 0 && <span aria-hidden="true">→ </span>}
              <button type="button" className="text-button" onClick={() => onOpenGroup(id)}>
                {group.name}
              </button>
            </span>
          )
        );
      })}
    </div>
  );

  return (
    <section className="panel global-activity" aria-labelledby="global-activity-title">
      <div className="panel-heading">
        <h2 id="global-activity-title">{t('Aktivität')}</h2>
        <button
          className="secondary-button compact-button"
          type="button"
          aria-pressed={view === 'log'}
          onClick={() => setView(view === 'log' ? 'payments' : 'log')}
        >
          {view === 'log' ? t('Buchungen') : t('Protokoll')}
        </button>
      </div>
      {view === 'log' ? (
        <AuditLogList
          events={mergedLog}
          loading={log.isLoading}
          error={log.isError && !log.data}
          memberNames={new Map()}
          renderContext={(event) =>
            groupLinks(contexts.get(event.id) ?? [], event.action === 'balance_transferred')
          }
        />
      ) : bookings.isLoading ? (
        <p role="status">{t('Buchungen werden geladen …')}</p>
      ) : bookings.isError && !bookings.data ? (
        <p className="error-text" role="alert">
          {t('Buchungen konnten nicht geladen werden.')}
        </p>
      ) : paymentRows.length === 0 ? (
        <p className="empty-state">{t('Noch keine Buchungen.')}</p>
      ) : (
        <ol className="audit-log-list">
          {paymentRows.map((booking) => (
            <li key={booking.id}>
              <div className="audit-log-heading">
                <strong>{displayExpenseName(booking)}</strong>
                <time dateTime={`${booking.created_at.replace(' ', 'T')}Z`}>
                  {auditDateLabel(booking.created_at)}
                </time>
              </div>
              {booking.has_receipt && <ReceiptIndicator />}
              {groupLinks(booking.group_ids, booking.is_transfer)}
              {booking.amount !== null && <span>{money(booking.amount, booking.currency)}</span>}
            </li>
          ))}
        </ol>
      )}
      {query.hasNextPage && (
        <button
          type="button"
          className="secondary-button load-older-expenses"
          disabled={query.isFetchingNextPage}
          onClick={() => void query.fetchNextPage()}
        >
          {query.isFetchingNextPage
            ? t('Wird geladen …')
            : query.isFetchNextPageError
              ? t('Erneut versuchen')
              : t('Ältere Einträge laden')}
        </button>
      )}
    </section>
  );
};

const KnownMemberPicker = ({
  groupId,
  busy,
  onAdd,
}: {
  groupId: number;
  busy: boolean;
  onAdd: (member: Member) => Promise<boolean>;
}) => {
  const [search, setSearch] = useState('');
  const [chosen, setChosen] = useState<Member[]>([]);
  const [adding, setAdding] = useState(false);
  const lookup = useQuery({
    queryKey: ['group', groupId, 'known-members', search.trim()],
    queryFn: () =>
      api<Member[]>(apiPathWithQuery(`groups/${groupId}/known-members`, { search: search.trim() })),
  });
  const matches = lookup.data ?? [];
  const disabled = busy || adding;

  async function submitSelection(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setAdding(true);
    try {
      // Keep unsuccessful selections available for retry.
      for (const member of chosen) {
        // eslint-disable-next-line no-await-in-loop -- Membership writes and refreshes are sequential.
        if (!(await onAdd(member))) {
          break;
        }
        setChosen((current) => current.filter(({ id }) => id !== member.id));
      }
    } finally {
      setAdding(false);
    }
  }

  return (
    <form className="member-invite" onSubmit={(event) => void submitSelection(event)}>
      <h3>{t('Mitglieder hinzufügen')}</h3>
      <input
        type="search"
        aria-label={t('Mitglieder nach Namen suchen')}
        placeholder={t('Nach Namen suchen')}
        value={search}
        onChange={(event) => setSearch(event.target.value)}
      />
      {matches.length > 0 && (
        <fieldset
          className="known-member-list"
          aria-label={t('Verfügbare Mitglieder')}
          disabled={disabled}
        >
          {matches.map((member) => (
            <label key={member.id}>
              <input
                type="checkbox"
                checked={chosen.some(({ id }) => id === member.id)}
                onChange={(event) => {
                  const checked = event.target.checked;
                  setChosen((current) =>
                    checked ? [...current, member] : current.filter(({ id }) => id !== member.id),
                  );
                }}
              />
              {member.display_name}
            </label>
          ))}
        </fieldset>
      )}
      {!lookup.isLoading && matches.length === 0 && (
        <p className="form-hint" role="status">
          {lookup.isError
            ? t('Mitglieder konnten nicht geladen werden.')
            : t('Keine passenden Mitglieder.')}
        </p>
      )}
      <button className="secondary-button" disabled={disabled || chosen.length === 0}>
        {t('Auswahl hinzufügen')}
        {chosen.length > 0 ? ` (${chosen.length})` : ''}
      </button>
    </form>
  );
};

const ReceiptIndicator = () => (
  <svg
    className="receipt-indicator"
    role="img"
    aria-label={t('Beleg vorhanden')}
    viewBox="0 0 24 24"
  >
    <path d="m8 12.5 6.7-6.7a3 3 0 0 1 4.2 4.2l-8.5 8.5a5 5 0 0 1-7.1-7.1l8.5-8.5" />
  </svg>
);

const CloseIcon = () => (
  <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
    <path d="M6 6l12 12M18 6L6 18" />
  </svg>
);

const PanelToggle = ({
  label,
  controls,
  expanded,
  onClick,
}: {
  label: string;
  controls: string;
  expanded: boolean;
  onClick: () => void;
}) => (
  <button
    className="compact-panel-toggle"
    type="button"
    aria-expanded={expanded}
    aria-controls={controls}
    onClick={onClick}
  >
    {label}
    <span aria-hidden="true">⌄</span>
  </button>
);

const RecurrenceButton = ({ active, onClick }: { active: boolean; onClick: () => void }) => (
  <button
    type="button"
    className="icon-button recurrence-button"
    aria-label={t('Wiederkehrende Zahlung')}
    aria-pressed={active}
    title={t('Wiederkehrende Zahlung')}
    onClick={onClick}
  >
    <svg viewBox="0 0 24 24" aria-hidden="true">
      <path d="M20 7v5h-5M4 17v-5h5M5.6 9a7 7 0 0 1 11.6-2L20 12M4 12l2.8 5a7 7 0 0 0 11.6-2" />
    </svg>
  </button>
);

const App = () => {
  const [themeMode, setThemeMode] = useState<ColorTheme>(readColorThemePreference);
  const [systemPrefersDark, setSystemPrefersDark] = useState(
    () => window.matchMedia('(prefers-color-scheme: dark)').matches,
  );
  const [groupId, setGroupId] = useState<number | null>(null);
  const opensImporter =
    window.splitproConfig.canImport &&
    new URLSearchParams(window.location.search).get('splitpro_admin_import') === '1';
  const [mobileView, setMobileView] = useState<'overview' | 'detail'>(
    opensImporter ? 'detail' : 'overview',
  );
  const [groupListExpanded, setGroupListExpanded] = useState(false);
  const [groupBalanceExpanded, setGroupBalanceExpanded] = useState(false);
  const [groupBalanceDialogOpen, setGroupBalanceDialogOpen] = useState(false);
  const [activityExpanded, setActivityExpanded] = useState(true);
  const [mobileActionsOpen, setMobileActionsOpen] = useState(false);
  const [exportMenuOpen, setExportMenuOpen] = useState(false);
  const [installHintDismissed, setInstallHintDismissed] = useState(() => {
    try {
      return window.localStorage.getItem('splitpro-install-hint-dismissed') === '1';
    } catch {
      return false;
    }
  });
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');
  const [errorSection, setErrorSection] = useState<'payers' | 'split' | null>(null);
  const [showGroupForm, setShowGroupForm] = useState(false);
  const [showSettledGroups, setShowSettledGroups] = useState(false);
  const [showCurrencyForm, setShowCurrencyForm] = useState(false);
  const [groupAvatarDraft, setGroupAvatarDraft] = useState<string | null>(null);
  const [groupCurrencyDraft, setGroupCurrencyDraft] = useState('EUR');
  const [showExpenseForm, setShowExpenseForm] = useState(false);
  const [expenseFilter, setExpenseFilter] = useState<'all' | 'mine'>('all');
  const [showImportForm, setShowImportForm] = useState(opensImporter);
  const [importFile, setImportFile] = useState<File | null>(null);
  const [createImportUsers, setCreateImportUsers] = useState(false);
  const [importPreview, setImportPreview] = useState<ImportPreview | null>(null);
  const [importMappings, setImportMappings] = useState<Record<string, string>>({});
  const [importPersonNames, setImportPersonNames] = useState<Record<string, string>>({});
  const [importSelectedGroups, setImportSelectedGroups] = useState<Record<string, boolean>>({});
  const [importRepaymentPersonMap, setImportRepaymentPersonMap] = useState<
    Record<string, Record<string, string>>
  >({});
  const [allowImportWithBalanceMismatch, setAllowImportWithBalanceMismatch] = useState(false);
  const [importPreviewLoading, setImportPreviewLoading] = useState(false);
  const selectedImportGroupIds = Object.entries(importSelectedGroups)
    .filter(([, selected]) => selected)
    .map(([id]) => id);
  const importPeopleForSelectedGroups = (importPreview?.people ?? []).filter((person) =>
    person.group_ids.some((selectedGroupId) => selectedImportGroupIds.includes(selectedGroupId)),
  );
  const selectedGroupsHaveBalanceMismatch = (importPreview?.groups ?? []).some(
    (group) => selectedImportGroupIds.includes(group.id) && group.balance_audit.matches !== true,
  );
  const selectedGroupsHaveInvalidBalanceSnapshot = (importPreview?.groups ?? []).some(
    (group) =>
      selectedImportGroupIds.includes(group.id) &&
      !group.balance_audit.opening_balance_snapshot_valid,
  );
  const [balanceDetailMetric, setBalanceDetailMetric] = useState<PersonalBalanceMetric | null>(
    null,
  );
  const [groupBalanceMemberId, setGroupBalanceMemberId] = useState<number | null>(null);
  const [transferTargetGroupId, setTransferTargetGroupId] = useState<number | null>(null);
  const [groupAuditOpen, setGroupAuditOpen] = useState(false);
  const [paymentAuditOpen, setPaymentAuditOpen] = useState(false);
  const [deleteComment, setDeleteComment] = useState('');
  const [seriesEditMode, setSeriesEditMode] = useState(false);
  const [seriesDraftExpense, setSeriesDraftExpense] = useState<Expense | null>(null);
  const [groupName, setGroupName] = useState('');
  const [expenseName, setExpenseName] = useState('');
  const [expenseAmount, setExpenseAmount] = useState('');
  const [expenseCurrency, setExpenseCurrency] = useState('EUR');
  const [memberInviteOpen, setMemberInviteOpen] = useState(false);
  const [expenseDate, setExpenseDate] = useState(() => new Date().toISOString().slice(0, 10));
  const [expenseSplitType, setExpenseSplitType] = useState<
    'EQUAL' | 'PERCENTAGE' | 'SHARE' | 'EXACT'
  >('EQUAL');
  const [expenseSplitValues, setExpenseSplitValues] = useState<Record<string, string>>({});
  const splitSelection = useRef<string[] | null>(null);
  const [showExpenseSplitSettings, setShowExpenseSplitSettings] = useState(false);
  const [receiptFile, setReceiptFile] = useState<File | null>(null);
  const [commentDraft, setCommentDraft] = useState('');
  const expenseEditLock = useRef<ExpenseEditLock | null>(null);
  const [editingExpenseId, setEditingExpenseId] = useState<string | null>(null);
  const [viewingExpenseId, setViewingExpenseId] = useState<string | null>(null);
  const [deleteExpenseId, setDeleteExpenseId] = useState<string | null>(null);
  const [expenseSearch, setExpenseSearch] = useState('');
  const [expenseSearchOpen, setExpenseSearchOpen] = useState(false);
  const expenseSearchToggle = useRef<HTMLButtonElement>(null);

  function closeExpenseSearch() {
    setExpenseSearchOpen(false);
    setExpenseSearch('');
  }

  const [olderExpenses, setOlderExpenses] = useState<Expense[]>([]);
  const [olderExpensesGroupId, setOlderExpensesGroupId] = useState<number | null>(null);
  const [hasMoreExpenses, setHasMoreExpenses] = useState(false);
  const [loadingOlderExpenses, setLoadingOlderExpenses] = useState(false);
  const [showGroupSettingsMenu, setShowGroupSettingsMenu] = useState(false);
  const [editSettlementTo, setEditSettlementTo] = useState('');
  const [settlementBalance, setSettlementBalance] = useState<Balance | null>(null);
  const [settlementGroupId, setSettlementGroupId] = useState<number | null>(null);
  const [settlementPayerId, setSettlementPayerId] = useState('');
  const [settlementRecipientId, setSettlementRecipientId] = useState('');
  const [settlementAmount, setSettlementAmount] = useState('');
  const [settlementCurrency, setSettlementCurrency] = useState('EUR');
  const [settlementDate, setSettlementDate] = useState('');
  const [settlementComment, setSettlementComment] = useState('');
  const [recurring, setRecurring] = useState(false);
  const [repeatInterval, setRepeatInterval] = useState('MONTHLY');
  const [nextRepeat, setNextRepeat] = useState('');
  const [payerId, setPayerId] = useState('');
  const [payerAmounts, setPayerAmounts] = useState<Record<string, string>>({});
  const [payerAmountsCustomized, setPayerAmountsCustomized] = useState(false);
  const [payerEditorOpen, setPayerEditorOpen] = useState(false);
  const [memberEmail, setMemberEmail] = useState('');
  const [inviteName, setInviteName] = useState('');
  const [createWordPressAccount, setCreateWordPressAccount] = useState(true);
  const queryClient = useQueryClient();
  useEffect(() => {
    const compactDesktop = window.matchMedia('(min-width: 761px) and (max-width: 1150px)');
    const resetPanels = (event: MediaQueryListEvent) => {
      if (event.matches) {
        setGroupListExpanded(false);
        setGroupBalanceExpanded(false);
        setActivityExpanded(true);
      }
    };
    compactDesktop.addEventListener('change', resetPanels);
    return () => compactDesktop.removeEventListener('change', resetPanels);
  }, []);

  useEffect(() => {
    const preference = window.matchMedia('(prefers-color-scheme: dark)');
    const updateSystemTheme = (event: MediaQueryListEvent) => setSystemPrefersDark(event.matches);
    preference.addEventListener('change', updateSystemTheme);
    return () => preference.removeEventListener('change', updateSystemTheme);
  }, []);
  const isDarkTheme = themeMode === 'dark' || (themeMode === 'system' && systemPrefersDark);
  const activeTheme = isDarkTheme ? 'dark' : 'light';
  useEffect(() => {
    document
      .querySelector<HTMLMetaElement>('meta[name="theme-color"]')
      ?.setAttribute('content', isDarkTheme ? '#242424' : '#f4f7f9');
  }, [isDarkTheme]);
  const groupsQuery = useQuery({ queryKey: ['groups'], queryFn: () => api<Group[]>('groups') });
  const groups = groupsQuery.data ?? EMPTY_GROUPS;
  const myGroupBalancesQuery = useQuery({
    queryKey: ['my', 'group-balances'],
    queryFn: () => api<MyGroupBalance[]>('me/group-balances'),
  });
  const groupBalancesById = useMemo(() => {
    const grouped = new Map<number, MyGroupBalance[]>();
    for (const balance of myGroupBalancesQuery.data ?? []) {
      const current = grouped.get(balance.group_id) ?? [];
      grouped.set(balance.group_id, [...current, balance]);
    }
    return grouped;
  }, [myGroupBalancesQuery.data]);
  const settledGroups = useMemo(() => {
    if (myGroupBalancesQuery.isLoading || myGroupBalancesQuery.isError) {
      return EMPTY_GROUPS;
    }
    return groups.filter(
      (group) =>
        !group.is_fallback &&
        group.has_expenses &&
        (groupBalancesById.get(group.id)?.length ?? 0) === 0,
    );
  }, [groupBalancesById, groups, myGroupBalancesQuery.isError, myGroupBalancesQuery.isLoading]);
  const navigationGroups = showSettledGroups
    ? groups
    : groups.filter((group) => !settledGroups.some((settled) => settled.id === group.id));
  const selectedGroupId =
    groupId ??
    groups.find((group) => group.is_last_expense_group && !group.archived_at)?.id ??
    groups.find((group) => !group.archived_at)?.id ??
    groups[0]?.id ??
    null;
  const membersQuery = useQuery({
    queryKey: ['group', selectedGroupId, 'members'],
    queryFn: () => api<Member[]>(`groups/${selectedGroupId}/members`),
    enabled: selectedGroupId !== null,
  });
  const settlementMembersQuery = useQuery({
    queryKey: ['group', settlementGroupId, 'settlement-members'],
    queryFn: () => api<Member[]>(`groups/${settlementGroupId}/members`),
    enabled: settlementGroupId !== null,
  });
  const settlementCurrenciesQuery = useQuery({
    queryKey: ['group', settlementGroupId, 'currencies'],
    queryFn: () => api<string[]>(`groups/${settlementGroupId}/currencies`),
    enabled: settlementGroupId !== null,
  });
  const settlementBalancesQuery = useQuery({
    queryKey: ['group', settlementGroupId, 'balances'],
    queryFn: () => api<Balance[]>(`groups/${settlementGroupId}/balances`),
    enabled: settlementGroupId !== null,
  });
  const settlementMembers = settlementMembersQuery.data ?? EMPTY_MEMBERS;
  const expensesQuery = useQuery({
    queryKey: ['group', selectedGroupId, 'expenses'],
    queryFn: () => api<Expense[]>(`groups/${selectedGroupId}/expenses`),
    enabled: selectedGroupId !== null,
  });
  const normalizedExpenseSearch = expenseSearch.trim();
  const expenseSearchQuery = useInfiniteQuery({
    queryKey: ['group', selectedGroupId, 'expenses', 'search', normalizedExpenseSearch],
    queryFn: ({ pageParam, signal }) =>
      api<Expense[]>(
        apiPathWithQuery(`groups/${selectedGroupId}/expenses`, {
          search: normalizedExpenseSearch,
          offset: String(pageParam),
        }),
        { signal },
      ),
    initialPageParam: 0,
    getNextPageParam: (lastPage, _pages, offset) =>
      lastPage.length === 100 ? offset + lastPage.length : undefined,
    enabled: selectedGroupId !== null && normalizedExpenseSearch.length > 0,
  });
  const balancesQuery = useQuery({
    queryKey: ['group', selectedGroupId, 'balances'],
    queryFn: () => api<Balance[]>(`groups/${selectedGroupId}/balances`),
    enabled: selectedGroupId !== null,
  });
  const attachmentsQuery = useInfiniteQuery({
    queryKey: ['group', selectedGroupId, 'attachments', editingExpenseId],
    queryFn: ({ pageParam, signal }) =>
      api<Attachment[]>(
        apiPathWithQuery(`groups/${selectedGroupId}/expenses/${editingExpenseId}/attachments`, {
          offset: String(pageParam),
        }),
        { signal },
      ),
    initialPageParam: 0,
    getNextPageParam: (lastPage, _pages, offset) =>
      lastPage.length === 30 ? offset + lastPage.length : undefined,
    enabled: selectedGroupId !== null && editingExpenseId !== null,
  });
  const commentsQuery = useInfiniteQuery({
    queryKey: ['group', selectedGroupId, 'comments', editingExpenseId],
    queryFn: ({ pageParam, signal }) =>
      api<Comment[]>(
        apiPathWithQuery(`groups/${selectedGroupId}/expenses/${editingExpenseId}/comments`, {
          offset: String(pageParam),
        }),
        { signal },
      ),
    initialPageParam: 0,
    getNextPageParam: (lastPage, _pages, offset) =>
      lastPage.length === 30 ? offset + lastPage.length : undefined,
    enabled: selectedGroupId !== null && editingExpenseId !== null,
  });
  const groupAuditQuery = useQuery({
    queryKey: ['group', selectedGroupId, 'activity'],
    queryFn: () => api<AuditEvent[]>(`groups/${selectedGroupId}/activity`),
    enabled: selectedGroupId !== null && groupAuditOpen,
  });
  const paymentAuditQuery = useQuery({
    queryKey: ['group', selectedGroupId, 'activity', editingExpenseId],
    queryFn: () =>
      api<AuditEvent[]>(
        `groups/${selectedGroupId}/expenses/${encodeURIComponent(editingExpenseId ?? '')}/activity`,
      ),
    enabled: selectedGroupId !== null && editingExpenseId !== null && paymentAuditOpen,
  });
  const members = membersQuery.data ?? EMPTY_MEMBERS;
  const settlementGroup = groups.find((group) => group.id === settlementGroupId) ?? null;
  const settlementMemberNames = useMemo(
    () => new Map(settlementMembers.map((member) => [member.id, member.display_name])),
    [settlementMembers],
  );
  const expenses = useMemo(() => {
    const activeOlder = olderExpensesGroupId === selectedGroupId ? olderExpenses : [];
    const combined = [...(expensesQuery.data ?? EMPTY_EXPENSES), ...activeOlder];
    return [...new Map(combined.map((expense) => [expense.id, expense])).values()];
  }, [expensesQuery.data, olderExpenses, olderExpensesGroupId, selectedGroupId]);
  const canLoadOlderExpenses =
    olderExpensesGroupId === selectedGroupId
      ? hasMoreExpenses
      : (expensesQuery.data?.length ?? 0) === 100;
  const expenseLoadError =
    normalizedExpenseSearch.length > 0 ? expenseSearchQuery.error : expensesQuery.error;
  const visibleExpenses = useMemo(() => {
    const currentUserId = window.splitproConfig.currentUserId;
    const normalizedSearch = normalizedExpenseSearch.toLocaleLowerCase(locale);
    const sourceExpenses = normalizedSearch
      ? (expenseSearchQuery.data?.pages.flat() ?? EMPTY_EXPENSES)
      : expenses;
    return sourceExpenses.filter((expense) => {
      if (
        expenseFilter === 'mine' &&
        !expense.payers.some((payer) => Number(payer.user_id) === currentUserId) &&
        !expense.participants.some((participant) => Number(participant.user_id) === currentUserId)
      ) {
        return false;
      }
      return (
        !normalizedSearch ||
        displayExpenseName(expense).toLocaleLowerCase(locale).includes(normalizedSearch)
      );
    });
  }, [expenseFilter, expenseSearchQuery.data, expenses, normalizedExpenseSearch]);
  const expenseMonthGroups = useMemo(() => {
    const groupsByMonth = new Map<string, { label: string; expenses: Expense[] }>();
    for (const expense of visibleExpenses) {
      const date = new Date(`${expense.expense_date.slice(0, 10)}T12:00:00`);
      const key = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
      const existing = groupsByMonth.get(key) ?? {
        label: new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric' }).format(date),
        expenses: [],
      };
      existing.expenses.push(expense);
      groupsByMonth.set(key, existing);
    }
    return [...groupsByMonth.entries()];
  }, [visibleExpenses]);
  const balances = balancesQuery.data ?? EMPTY_BALANCES;
  const simplifiedBalances = useMemo(() => simplifyGroupBalances(balances), [balances]);
  const settlementUserId = String(window.splitproConfig.currentUserId);
  const ownGroupTransfers = simplifiedBalances.filter(
    ({ user_id, friend_id }) => user_id === settlementUserId || friend_id === settlementUserId,
  );
  const personalGroupSettlement =
    ownGroupTransfers.find(({ user_id, amount }) =>
      user_id === settlementUserId ? BigInt(amount) < 0n : BigInt(amount) > 0n,
    ) ?? ownGroupTransfers[0];
  const settlementMaxAmount = useMemo(
    () =>
      maximumUsefulSettlementAmount(
        settlementBalancesQuery.data ?? EMPTY_BALANCES,
        settlementPayerId,
        settlementRecipientId,
        settlementBalance?.currency ?? '',
      ),
    [
      settlementBalance?.currency,
      settlementBalancesQuery.data,
      settlementPayerId,
      settlementRecipientId,
    ],
  );
  const attachments = attachmentsQuery.data?.pages.flat() ?? EMPTY_ATTACHMENTS;
  const comments = commentsQuery.data?.pages.flat() ?? EMPTY_COMMENTS;
  const personalBalanceByCurrency = useMemo(() => {
    const totals = new Map<string, { credit: bigint; debt: bigint }>();
    const ensureCurrency = (currency: string) => {
      if (!totals.has(currency)) {
        totals.set(currency, { credit: 0n, debt: 0n });
      }
    };
    for (const group of groups) {
      if (!group.is_fallback) {
        ensureCurrency(group.default_currency || 'EUR');
      }
    }
    for (const balance of myGroupBalancesQuery.data ?? []) {
      const amount = BigInt(balance.amount);
      const current = totals.get(balance.currency) ?? { credit: 0n, debt: 0n };
      ensureCurrency(balance.currency);
      totals.set(
        balance.currency,
        amount > 0n
          ? { ...current, credit: current.credit + amount }
          : { ...current, debt: current.debt - amount },
      );
    }
    if (totals.size === 0) {
      ensureCurrency('EUR');
    }
    return [...totals.entries()].sort(([left], [right]) => left.localeCompare(right));
  }, [groups, myGroupBalancesQuery.data]);
  const personalBalanceMetrics: {
    label: PersonalBalanceMetric;
    amount: (credit: bigint, debt: bigint) => bigint;
    className: string;
    signed: boolean;
  }[] = [
    {
      label: 'Gesamtbilanz',
      amount: (credit, debt) => credit - debt,
      className: 'overall-net',
      signed: true,
    },
    {
      label: 'Du schuldest',
      amount: (_credit, debt) => debt,
      className: 'balance-debit',
      signed: false,
    },
    {
      label: 'Du bekommst',
      amount: (credit, _debt) => credit,
      className: 'balance-credit',
      signed: false,
    },
  ];
  const personalBalanceDetailsQuery = useQuery({
    queryKey: [
      'my',
      'balance-details',
      groups.filter((group) => !group.is_fallback).map((group) => group.id),
    ],
    enabled: balanceDetailMetric !== null,
    queryFn: async () => {
      const currentUserId = window.splitproConfig.currentUserId;
      const detailGroups = groups.filter((group) => !group.is_fallback);
      const results = await Promise.all(
        detailGroups.map(async (group) => {
          const [groupBalances, groupMembers] = await Promise.all([
            api<Balance[]>(`groups/${group.id}/balances`),
            api<Member[]>(`groups/${group.id}/members`),
          ]);
          const memberNames = new Map(
            groupMembers.map((member) => [member.id, member.display_name]),
          );
          return simplifyGroupBalances(groupBalances).flatMap(
            (balance): PersonalBalanceDetail[] => {
              const userId = Number(balance.user_id);
              const friendId = Number(balance.friend_id);
              if (userId !== currentUserId && friendId !== currentUserId) {
                return [];
              }
              const amount = BigInt(balance.amount);
              const personalAmount = userId === currentUserId ? amount : -amount;
              if (personalAmount === 0n) {
                return [];
              }
              return [
                {
                  group_id: group.id,
                  group_name: group.name,
                  person_id: userId === currentUserId ? friendId : userId,
                  person_name:
                    memberNames.get(userId === currentUserId ? friendId : userId) ?? t('Mitglied'),
                  currency: balance.currency,
                  amount: (personalAmount > 0n ? personalAmount : -personalAmount).toString(),
                  direction: personalAmount > 0n ? 'receive' : 'owe',
                },
              ];
            },
          );
        }),
      );
      return results
        .flat()
        .sort(
          (left, right) =>
            left.group_name.localeCompare(right.group_name, locale) ||
            left.person_name.localeCompare(right.person_name, locale) ||
            left.currency.localeCompare(right.currency),
        );
    },
  });

  const loadGroups = useCallback(async () => {
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['groups'] }),
      queryClient.invalidateQueries({ queryKey: ['my', 'activity'] }),
      queryClient.invalidateQueries({ queryKey: ['my', 'group-balances'] }),
    ]);
  }, [queryClient]);

  const currentGroup = groups.find((group) => group.id === selectedGroupId) ?? null;
  const transferableTargetsQuery = useQuery({
    queryKey: [
      'group',
      selectedGroupId,
      'balance-transfer-targets',
      groups.filter((group) => !group.is_fallback).map((group) => group.id),
    ],
    enabled: Boolean(
      currentGroup && !currentGroup.is_fallback && !currentGroup.archived_at && balances.length > 0,
    ),
    queryFn: async () => {
      if (!currentGroup) {
        return [];
      }
      if (balances.some((balance) => balance.currency !== 'EUR')) {
        return [];
      }
      const involvedIds = new Set(
        balances.flatMap((balance) => [Number(balance.user_id), Number(balance.friend_id)]),
      );
      const candidates = groups.filter(
        (group) => group.id !== currentGroup.id && !group.is_fallback && !group.archived_at,
      );
      const membershipResults = await Promise.allSettled(
        candidates.map(async (group) => ({
          group,
          members: await api<Member[]>(`groups/${group.id}/members`),
        })),
      );
      const fulfilledMemberships = membershipResults
        .filter((result) => result.status === 'fulfilled')
        .map((result) => result.value);
      return fulfilledMemberships
        .filter(({ members: groupMembers }) => {
          const memberIds = new Set(groupMembers.map((member) => member.id));
          return [...involvedIds].every((id) => memberIds.has(id));
        })
        .map(({ group }) => group);
    },
  });
  const prefetchGroup = useCallback(
    (id: number) => {
      void Promise.all([
        queryClient.prefetchQuery({
          queryKey: ['group', id, 'members'],
          queryFn: () => api<Member[]>(`groups/${id}/members`),
        }),
        queryClient.prefetchQuery({
          queryKey: ['group', id, 'expenses'],
          queryFn: () => api<Expense[]>(`groups/${id}/expenses`),
        }),
        queryClient.prefetchQuery({
          queryKey: ['group', id, 'balances'],
          queryFn: () => api<Balance[]>(`groups/${id}/balances`),
        }),
      ]);
    },
    [queryClient],
  );
  const myBalances = useMemo(() => {
    const net = new Map<string, bigint>();
    for (const balance of balances) {
      const amount = BigInt(balance.amount);
      if (Number(balance.user_id) === window.splitproConfig.currentUserId) {
        net.set(balance.currency, (net.get(balance.currency) ?? 0n) + amount);
      }
      if (Number(balance.friend_id) === window.splitproConfig.currentUserId) {
        net.set(balance.currency, (net.get(balance.currency) ?? 0n) - amount);
      }
    }
    return [...net.entries()].filter(([, amount]) => amount !== 0n);
  }, [balances]);
  const exchangeRatesQuery = useQuery({
    queryKey: ['exchange-rates'],
    queryFn: () => api<ExchangeRates>('exchange-rates'),
    enabled: Boolean(
      (currentGroup &&
        !currentGroup.is_fallback &&
        (showExpenseForm || showGroupSettingsMenu || viewingExpenseId)) ||
      settlementGroup,
    ),
    staleTime: 60 * 60 * 1000,
  });
  const conversionTarget = currentGroup && !currentGroup.is_fallback ? 'EUR' : null;
  const conversionNeeded = Boolean(conversionTarget && expenseCurrency !== conversionTarget);
  const settlementRates = exchangeRatesQuery.data?.rates;
  const settlementCurrencyOfBalance = settlementBalance?.currency ?? 'EUR';
  const settlementRate = Number(settlementRates?.[settlementCurrency]);
  const balanceCurrencyRate = Number(settlementRates?.[settlementCurrencyOfBalance]);
  const settlementEnteredAmount = parseAmount(settlementAmount);
  const convertedSettlementAmount =
    settlementCurrency !== settlementCurrencyOfBalance &&
    settlementEnteredAmount !== null &&
    settlementRate > 0 &&
    balanceCurrencyRate > 0
      ? Math.round((Number(settlementEnteredAmount) * balanceCurrencyRate) / settlementRate)
      : null;

  const settlementConvertedPreview =
    convertedSettlementAmount !== null && Number.isSafeInteger(convertedSettlementAmount)
      ? convertedSettlementAmount
      : null;

  const parsedExpenseAmount = parseAmount(expenseAmount);
  const exactSplitRemaining =
    parsedExpenseAmount === null
      ? null
      : parsedExpenseAmount -
        members.reduce(
          (sum, member) => sum + (parseAmount(expenseSplitValues[String(member.id)] ?? '') ?? 0n),
          0n,
        );
  const percentageSplitRemaining =
    10000n -
    members.reduce(
      (sum, member) => sum + (parseAmount(expenseSplitValues[String(member.id)] ?? '') ?? 0n),
      0n,
    );
  const sourceRate = exchangeRatesQuery.data?.rates[expenseCurrency];
  const targetRate = conversionTarget
    ? exchangeRatesQuery.data?.rates[conversionTarget]
    : undefined;
  const convertedPreview =
    conversionNeeded && parsedExpenseAmount !== null && sourceRate && targetRate
      ? BigInt(Math.round((Number(parsedExpenseAmount) * Number(targetRate)) / Number(sourceRate)))
      : null;
  const selectedPayerId = members.some((member) => String(member.id) === payerId)
    ? payerId
    : String(members[0]?.id ?? '');
  const selectedSplitMemberCount = members.filter(
    (member) => (expenseSplitValues[String(member.id)] ?? '1') !== '0',
  ).length;
  const allSplitMembersSelected = selectedSplitMemberCount === members.length;
  const equalSplitSummary = allSplitMembersSelected
    ? t('Gleichmäßig')
    : t('Gleichmäßig ({0} von {1})', selectedSplitMemberCount, members.length);
  const splitSelectionToggle = expenseSplitType === 'EQUAL' && members.length > 0 && (
    <label className="split-check-option split-selection-toggle">
      {t('Alle')}
      <input
        type="checkbox"
        checked={allSplitMembersSelected}
        ref={(input) => {
          if (input) {
            input.indeterminate = selectedSplitMemberCount > 0 && !allSplitMembersSelected;
          }
        }}
        onChange={(event) => {
          const value = event.target.checked ? '1' : '0';
          setExpenseSplitValues(
            Object.fromEntries(members.map((member) => [String(member.id), value])),
          );
        }}
      />
    </label>
  );
  function changeExpenseSplitType(type: ExpenseSplitType) {
    const ids = members.map((member) => String(member.id));
    if (expenseSplitType === 'EQUAL' || splitSelection.current === null) {
      splitSelection.current = ids.filter((id) =>
        expenseSplitType === 'EQUAL'
          ? expenseSplitValues[id] !== '0'
          : (parseAmount(expenseSplitValues[id] ?? '') ?? 0n) > 0n,
      );
    }
    setExpenseSplitType(type);
    setExpenseSplitValues(seedSplitValues(type, expenseAmount, ids, splitSelection.current));
  }

  function suggestNextRepeat(interval: string) {
    const today = new Date().toLocaleDateString('sv-SE');
    const startDate = seriesEditMode && expenseDate < today ? today : expenseDate;
    setNextRepeat(nextRecurrenceDate(startDate, interval));
  }

  function changeRepeatInterval(interval: string) {
    setRepeatInterval(interval);
    suggestNextRepeat(interval);
  }

  function toggleRecurrence() {
    setRecurring(!recurring);
    if (!recurring && !nextRepeat) {
      suggestNextRepeat(repeatInterval);
    }
  }

  const selectedPayerIds = Object.keys(payerAmounts);
  const primaryPayerId = selectedPayerIds[0] ?? selectedPayerId;
  const primaryPayerName =
    Number(primaryPayerId) === window.splitproConfig.currentUserId
      ? t('dir')
      : (members.find((member) => String(member.id) === primaryPayerId)?.display_name ?? t('dir'));
  const payerSummary =
    selectedPayerIds.length > 1
      ? t(
          '{0} und {1} weitere {2}',
          primaryPayerName,
          selectedPayerIds.length - 1,
          selectedPayerIds.length === 2 ? t('Person') : t('Personen'),
        )
      : primaryPayerName;
  const ownBalanceValue = balancesQuery.isLoading ? (
    <strong className="loading-copy" aria-label={t('Gruppensaldo wird geladen')}>
      {t('Wird geladen …')}
    </strong>
  ) : myBalances.length === 0 ? (
    <strong>{t('Alles ausgeglichen')}</strong>
  ) : (
    <strong className="own-balance-values">
      {myBalances.map(([currency, amount]) => (
        <span className={amount > 0n ? 'balance-credit' : 'balance-debit'} key={currency}>
          {amount > 0n ? '+' : '−'}
          {money(amount > 0n ? amount : -amount, '')}
        </span>
      ))}
    </strong>
  );
  const memberNames = useMemo(
    () => new Map(members.map((member) => [member.id, member.display_name])),
    [members],
  );
  const groupBalanceSummaries = useMemo(() => {
    const totals = new Map<number, Map<string, bigint>>();
    for (const member of members) {
      totals.set(member.id, new Map());
    }
    for (const balance of simplifiedBalances) {
      const amount = BigInt(balance.amount);
      for (const [memberId, delta] of [
        [Number(balance.user_id), amount],
        [Number(balance.friend_id), -amount],
      ] as const) {
        const byCurrency = totals.get(memberId);
        if (byCurrency) {
          byCurrency.set(balance.currency, (byCurrency.get(balance.currency) ?? 0n) + delta);
        }
      }
    }
    return members.map((member) => ({
      member,
      balances: [...(totals.get(member.id) ?? new Map<string, bigint>()).entries()]
        .filter(([, amount]) => amount !== 0n)
        .sort(([left], [right]) => left.localeCompare(right)),
    }));
  }, [members, simplifiedBalances]);
  const selectedGroupBalanceMember =
    members.find((member) => member.id === groupBalanceMemberId) ?? null;
  const selectedMemberTransfers =
    groupBalanceMemberId === null
      ? []
      : simplifiedBalances.filter(
          (balance) =>
            Number(balance.user_id) === groupBalanceMemberId ||
            Number(balance.friend_id) === groupBalanceMemberId,
        );
  const detailExpenseId = viewingExpenseId ?? editingExpenseId ?? deleteExpenseId;
  const detailExpense = useQuery({
    queryKey: ['group', selectedGroupId, 'expense-detail', detailExpenseId],
    queryFn: () => api<Expense>(`groups/${selectedGroupId}/expenses/${detailExpenseId}`),
    enabled: selectedGroupId !== null && detailExpenseId !== null,
  }).data;
  const editingExpense =
    expenses.find((expense) => expense.id === editingExpenseId) ??
    (detailExpense?.id === editingExpenseId ? detailExpense : null) ??
    (seriesEditMode ? seriesDraftExpense : null);
  const canToggleEditedRecurrence =
    seriesEditMode ||
    Boolean(editingExpense && !editingExpense.repeat_interval && !editingExpense.recurring_id);
  const viewingExpense =
    expenses.find((expense) => expense.id === viewingExpenseId) ??
    (detailExpense?.id === viewingExpenseId ? detailExpense : null);
  const deletingExpense =
    expenses.find((expense) => expense.id === deleteExpenseId) ??
    (detailExpense?.id === deleteExpenseId ? detailExpense : null);
  const mirrorPayment =
    viewingExpenseId === detailExpense?.id ? detailExpense?.mirror_payment : null;
  const mirrorGroup = groups.find((group) => group.id === mirrorPayment?.group_id);

  async function openPaymentInGroup(targetGroupId: number, expenseId: string) {
    setBusy(true);
    setError('');
    try {
      await queryClient.fetchQuery({
        queryKey: ['group', targetGroupId, 'expense-detail', expenseId],
        queryFn: () => api<Expense>(`groups/${targetGroupId}/expenses/${expenseId}`),
      });
      if (targetGroupId !== selectedGroupId) {
        openGroup(targetGroupId);
      }
      setViewingExpenseId(expenseId);
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Zahlung konnte nicht geladen werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  const clearExpenseLock = useCallback(() => {
    if (expenseEditLock.current) {
      releaseExpenseLock(expenseEditLock.current);
      expenseEditLock.current = null;
    }
  }, []);

  useEffect(() => {
    if (!editingExpenseId) {
      return undefined;
    }
    const timer = window.setInterval(() => {
      const lock = expenseEditLock.current;
      if (lock) {
        void api(lock.path, {
          method: 'POST',
          headers: { 'X-SplitPro-Edit-Lock': lock.token },
        }).catch((reason: unknown) => {
          if (
            expenseEditLock.current === lock &&
            errorStatus(reason) === 409 &&
            reason instanceof Error
          ) {
            setError(reason.message);
          }
        });
      }
    }, 30_000);
    window.addEventListener('pagehide', clearExpenseLock);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener('pagehide', clearExpenseLock);
    };
  }, [clearExpenseLock, editingExpenseId]);

  async function loadLockedExpense(path: string, series = false) {
    const lockPath = `${path}/edit-lock`;
    const previous = expenseEditLock.current;
    const lock =
      previous?.path === lockPath
        ? previous
        : { path: lockPath, ...(await api<{ token: string }>(lockPath, { method: 'POST' })) };
    try {
      const details = await api<Expense & { participants: ExpenseParticipant[] }>(
        series ? `${path}/series` : path,
      );
      expenseEditLock.current = lock;
      if (previous && previous !== lock) {
        releaseExpenseLock(previous);
      }
      return details;
    } catch (reason) {
      if (lock !== previous) {
        releaseExpenseLock(lock);
      }
      throw reason;
    }
  }

  const closeExpenseEditor = useCallback(() => {
    clearExpenseLock();
    setEditingExpenseId(null);
    setViewingExpenseId(null);
    setPaymentAuditOpen(false);
    setSeriesEditMode(false);
    setSeriesDraftExpense(null);
  }, [clearExpenseLock]);

  useEffect(() => {
    if (
      !showExpenseForm &&
      !memberInviteOpen &&
      !exportMenuOpen &&
      !editingExpenseId &&
      !settlementBalance &&
      !balanceDetailMetric &&
      !groupBalanceDialogOpen &&
      null === groupBalanceMemberId &&
      null === transferTargetGroupId
    ) {
      return undefined;
    }
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key !== 'Escape') {
        return;
      }
      setShowExpenseForm(false);
      setMemberInviteOpen(false);
      setExportMenuOpen(false);
      closeExpenseEditor();
      setSettlementBalance(null);
      setSettlementGroupId(null);
      setBalanceDetailMetric(null);
      if (groupBalanceMemberId === null) {
        setGroupBalanceDialogOpen(false);
      }
      setGroupBalanceMemberId(null);
      setTransferTargetGroupId(null);
    };
    window.addEventListener('keydown', closeOnEscape);
    return () => window.removeEventListener('keydown', closeOnEscape);
  }, [
    balanceDetailMetric,
    closeExpenseEditor,
    editingExpenseId,
    exportMenuOpen,
    groupBalanceDialogOpen,
    groupBalanceMemberId,
    memberInviteOpen,
    settlementBalance,
    showExpenseForm,
    transferTargetGroupId,
  ]);

  const refreshGroup = useCallback(
    async (
      id: number,
      resources: (
        | 'members'
        | 'expenses'
        | 'balances'
        | 'attachments'
        | 'comments'
        | 'activity'
        | 'my-balances'
        | 'currencies'
      )[],
    ) => {
      await Promise.all(
        [
          ...new Set(
            resources.includes('balances') ? [...resources, 'members' as const] : resources,
          ),
        ].map((resource) =>
          queryClient.invalidateQueries({
            queryKey:
              resource === 'my-balances' ? ['my', 'group-balances'] : ['group', id, resource],
          }),
        ),
      );
    },
    [queryClient],
  );

  // Keep the app shell mounted while switching groups. Only the initial group
  // List load needs the full-screen startup state; detail queries load in place.
  const loading = groupsQuery.isLoading;
  const queryError =
    groupsQuery.error ??
    membersQuery.error ??
    expensesQuery.error ??
    balancesQuery.error ??
    attachmentsQuery.error ??
    commentsQuery.error;
  const isSignedOut = queryError !== null && errorStatus(queryError) === 401;
  const visibleError =
    error ||
    (queryError instanceof Error && errorStatus(queryError) !== 401 ? queryError.message : '');

  function openGroup(id: number) {
    setGroupAvatarDraft(null);
    setMemberInviteOpen(false);
    setGroupListExpanded(false);
    setGroupBalanceExpanded(false);
    setGroupBalanceDialogOpen(false);
    setActivityExpanded(true);
    closeExpenseSearch();
    setGroupId(id);
    setMobileView('detail');
    setShowGroupSettingsMenu(false);
    setNotice('');
  }

  function openExpenseForm() {
    if (!currentGroup) {
      setShowGroupForm(true);
      return;
    }
    setError('');
    setExpenseCurrency(currentGroup.default_currency || 'EUR');
    const defaultPayerId = members.some(
      (member) => member.id === window.splitproConfig.currentUserId,
    )
      ? String(window.splitproConfig.currentUserId)
      : String(members[0]?.id ?? '');
    setPayerId(defaultPayerId);
    setPayerAmounts(defaultPayerId ? { [defaultPayerId]: expenseAmount } : {});
    setPayerAmountsCustomized(false);
    setPayerEditorOpen(false);
    const defaultType = currentGroup.default_split?.split_type ?? 'EQUAL';
    splitSelection.current = null;
    setExpenseSplitType(defaultType);
    setExpenseSplitValues(
      Object.fromEntries(
        members.map((member) => {
          const raw = currentGroup.default_split?.shares[String(member.id)];
          if (defaultType === 'PERCENTAGE' && raw !== undefined) {
            const basisPoints = BigInt(raw);
            return [
              String(member.id),
              `${basisPoints / 100n}.${String(basisPoints % 100n).padStart(2, '0')}`,
            ];
          }
          return [String(member.id), raw ?? '1'];
        }),
      ),
    );
    setShowExpenseSplitSettings(false);
    setRecurring(false);
    setRepeatInterval('MONTHLY');
    setNextRepeat('');
    setMobileView('detail');
    setShowExpenseForm(true);
  }

  function togglePayer(memberId: string, checked: boolean) {
    const currentIds = Object.keys(payerAmounts);
    const nextIds = checked
      ? [...currentIds, memberId]
      : currentIds.filter((id) => id !== memberId);
    setPayerAmounts(splitPayerAmountEvenly(expenseAmount, nextIds));
    setPayerAmountsCustomized(false);
    if (nextIds[0]) {
      setPayerId(nextIds[0]);
    }
    setError('');
  }

  async function createGroup(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    setError('');
    try {
      const group = await api<Group>('groups', {
        method: 'POST',
        body: JSON.stringify({ name: groupName, default_currency: 'EUR' }),
      });
      setGroupName('');
      setShowGroupForm(false);
      await loadGroups();
      openGroup(group.id);
      setShowGroupSettingsMenu(true);
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Die Gruppe konnte nicht erstellt werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function createExpense(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!currentGroup) {
      return;
    }
    const total = parseAmount(expenseAmount);
    if (total === null || total <= 0n) {
      setError(t('Gib einen positiven Betrag mit höchstens zwei Nachkommastellen ein.'));
      return;
    }
    if (members.length < 2) {
      setError(t('Für eine Zahlung braucht die Gruppe mindestens zwei Mitglieder.'));
      return;
    }
    const payerIds = Object.keys(payerAmounts);
    const payer = Number(payerIds[0] ?? selectedPayerId);
    if (!members.some((member) => member.id === payer)) {
      setError(t('Wähle mindestens eine Person aus, die bezahlt hat.'));
      return;
    }
    const payerContributions = payerIds.map((id) => ({
      user_id: Number(id),
      amount: parseAmount(payerAmounts[id] ?? '') ?? -1n,
    }));
    if (
      payerContributions.some((contribution) => contribution.amount <= 0n) ||
      payerContributions.reduce((sum, contribution) => sum + contribution.amount, 0n) !== total
    ) {
      setError(t('Gesamtbetrag passt nicht zur Aufteilung.'));
      setErrorSection('payers');
      return;
    }
    const splitType = expenseSplitType;
    const allocationResult = calculateExpenseShares(
      total,
      splitType,
      members.map((member) => expenseSplitValues[String(member.id)] ?? ''),
    );
    if (!allocationResult.ok) {
      setError(t('Gesamtbetrag passt nicht zur Aufteilung.'));
      setErrorSection('split');
      return;
    }
    const participants = buildExpenseParticipantBalances(
      members.map((member) => member.id),
      allocationResult.allocations,
      payerContributions,
      payer,
    );

    setBusy(true);
    setError('');
    setErrorSection(null);
    try {
      const createdExpense = await api<Expense>(`groups/${currentGroup.id}/expenses`, {
        method: 'POST',
        body: JSON.stringify({
          name: expenseName,
          currency: expenseCurrency,
          paid_by: payer,
          amount: total.toString(),
          payers: payerContributions.map((contribution) => ({
            user_id: contribution.user_id,
            amount: contribution.amount.toString(),
          })),
          split_type: splitType,
          expense_date: expenseDate,
          participants,
          ...(recurring ? { repeat_interval: repeatInterval, next_repeat: nextRepeat } : {}),
        }),
      });
      setGroupId(currentGroup.id);
      if (receiptFile) {
        const formData = new FormData();
        formData.set('file', receiptFile);
        try {
          await api<Attachment>(
            `groups/${currentGroup.id}/expenses/${createdExpense.id}/attachments`,
            { method: 'POST', body: formData },
          );
        } catch (reason) {
          setExpenseName('');
          setExpenseAmount('');
          setReceiptFile(null);
          setRecurring(false);
          setShowExpenseForm(false);
          setError(
            reason instanceof Error
              ? t('Zahlung gespeichert; Beleg-Upload fehlgeschlagen: {0}', reason.message)
              : t('Zahlung gespeichert, aber der Beleg konnte nicht hochgeladen werden.'),
          );
          await refreshGroup(currentGroup.id, [
            'expenses',
            'balances',
            'my-balances',
            'activity',
            'currencies',
          ]);
          return;
        }
      }
      setExpenseName('');
      setExpenseAmount('');
      const hadReceipt = receiptFile !== null;
      setReceiptFile(null);
      setRecurring(false);
      setShowExpenseForm(false);
      setNotice(t('Zahlung gespeichert.'));
      const refreshedResources: (
        | 'expenses'
        | 'balances'
        | 'my-balances'
        | 'attachments'
        | 'activity'
        | 'currencies'
      )[] = ['expenses', 'balances', 'my-balances', 'activity', 'currencies'];
      if (hadReceipt) {
        refreshedResources.push('attachments');
      }
      await refreshGroup(currentGroup.id, refreshedResources);
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : t('Die Zahlung konnte nicht gespeichert werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function uploadReceipt(expenseId: string, file: File) {
    if (!currentGroup) {
      return;
    }
    const formData = new FormData();
    formData.set('file', file);
    setBusy(true);
    setError('');
    try {
      await api<Attachment>(`groups/${currentGroup.id}/expenses/${expenseId}/attachments`, {
        method: 'POST',
        body: formData,
      });
      setNotice(t('Beleg an die Zahlung angehängt.'));
      await refreshGroup(currentGroup.id, ['attachments', 'expenses', 'activity']);
      await queryClient.invalidateQueries({ queryKey: ['my', 'activity'] });
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Beleg konnte nicht hochgeladen werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function addComment(event: React.FormEvent<HTMLFormElement>, expenseId: string) {
    event.preventDefault();
    if (!currentGroup || !commentDraft.trim()) {
      return;
    }
    setBusy(true);
    setError('');
    try {
      await api<Comment>(`groups/${currentGroup.id}/expenses/${expenseId}/comments`, {
        method: 'POST',
        body: JSON.stringify({ body: commentDraft }),
      });
      setCommentDraft('');
      setNotice(t('Kommentar gespeichert.'));
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['group', currentGroup.id, 'comments'] }),
        queryClient.invalidateQueries({ queryKey: ['group', currentGroup.id, 'activity'] }),
      ]);
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Kommentar konnte nicht gespeichert werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function openExpenseEdit(expense: Expense) {
    if (!currentGroup) {
      return;
    }
    setBusy(true);
    setError('');
    try {
      const details = await loadLockedExpense(`groups/${currentGroup.id}/expenses/${expense.id}`);
      populateExpenseForm(details);
      setCommentDraft('');
      setPaymentAuditOpen(false);
      setDeleteComment('');
      setSeriesEditMode(false);
      setSeriesDraftExpense(null);
      setViewingExpenseId(null);
      setEditingExpenseId(details.id);
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Zahlung konnte nicht geladen werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function loadOlderExpenses() {
    if (!currentGroup || loadingOlderExpenses || expenses.length === 0) {
      return;
    }
    setLoadingOlderExpenses(true);
    try {
      const next = await api<Expense[]>(
        `groups/${currentGroup.id}/expenses?offset=${expenses.length}`,
      );
      setOlderExpenses((current) =>
        olderExpensesGroupId === currentGroup.id ? [...current, ...next] : next,
      );
      setOlderExpensesGroupId(currentGroup.id);
      setHasMoreExpenses(next.length === 100);
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : t('Ältere Zahlungen konnten nicht geladen werden.'),
      );
    } finally {
      setLoadingOlderExpenses(false);
    }
  }

  function populateExpenseForm(details: Expense & { participants: ExpenseParticipant[] }) {
    setExpenseName(details.name);
    setExpenseAmount(amountInput(details.amount));
    setExpenseCurrency(details.currency);
    setExpenseDate(details.expense_date?.slice(0, 10) ?? '');
    setPayerId(details.paid_by);
    const restoredPayerRows = details.payers ?? [
      { user_id: details.paid_by, amount: details.amount },
    ];
    restoredPayerRows.sort((left, right) =>
      left.user_id === details.paid_by ? -1 : right.user_id === details.paid_by ? 1 : 0,
    );
    const restoredPayers = Object.fromEntries(
      restoredPayerRows.map((payer) => [payer.user_id, amountInput(payer.amount)]),
    );
    setPayerAmounts(restoredPayers);
    setPayerAmountsCustomized(true);
    setPayerEditorOpen(restoredPayerRows.length > 1);
    if (details.split_type === 'SETTLEMENT') {
      setEditSettlementTo(
        details.participants.find((participant) => participant.user_id !== details.paid_by)
          ?.user_id ?? '',
      );
    } else {
      const supportedType =
        details.split_type === 'PERCENTAGE' ||
        details.split_type === 'SHARE' ||
        details.split_type === 'EXACT'
          ? details.split_type
          : 'EQUAL';
      splitSelection.current = null;
      setExpenseSplitType(supportedType);
      const payerContributions = new Map(
        Object.entries(restoredPayers).map(([id, amount]) => [id, parseAmount(amount) ?? 0n]),
      );
      const shares = new Map(
        details.participants.map((participant) => {
          const participantAmount = BigInt(participant.amount);
          return [
            participant.user_id,
            (payerContributions.get(participant.user_id) ?? 0n) - participantAmount,
          ];
        }),
      );
      const fullShares = members.map((member) => shares.get(String(member.id)) ?? 0n);
      const percentageBasisPoints = fullShares.map((share) =>
        BigInt(details.amount) > 0n ? (share * 10000n) / BigInt(details.amount) : 0n,
      );
      if (supportedType === 'PERCENTAGE') {
        const remainder = 10000n - percentageBasisPoints.reduce((sum, value) => sum + value, 0n);
        const payerIndex = members.findIndex((member) => String(member.id) === details.paid_by);
        if (payerIndex >= 0 && remainder > 0n) {
          percentageBasisPoints[payerIndex] = (percentageBasisPoints[payerIndex] ?? 0n) + remainder;
        }
      }
      setExpenseSplitValues(
        Object.fromEntries(
          members.map((member, index) => {
            const share = fullShares[index] ?? 0n;
            if (supportedType === 'EQUAL') {
              return [String(member.id), share > 0n ? '1' : '0'];
            }
            if (supportedType === 'EXACT') {
              return [String(member.id), amountInput(share.toString())];
            }
            if (supportedType === 'SHARE') {
              return [String(member.id), share.toString()];
            }
            const basisPoints = percentageBasisPoints[index] ?? 0n;
            return [
              String(member.id),
              `${basisPoints / 100n}.${String(basisPoints % 100n).padStart(2, '0')}`,
            ];
          }),
        ),
      );
    }
    setRecurring(Boolean(details.repeat_interval));
    setRepeatInterval(details.repeat_interval ?? 'MONTHLY');
    setNextRepeat(details.next_repeat ?? '');
  }

  async function openSeriesEdit(expense: Expense) {
    if (!currentGroup) {
      return;
    }
    const seriesId = expense.recurring_id ?? expense.id;
    setBusy(true);
    setError('');
    try {
      const details = await loadLockedExpense(
        `groups/${currentGroup.id}/expenses/${seriesId}`,
        true,
      );
      populateExpenseForm(details);
      setSeriesEditMode(true);
      setSeriesDraftExpense(details);
      setPaymentAuditOpen(false);
      setDeleteComment('');
      setEditingExpenseId(details.id);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : t('Serie konnte nicht geladen werden.'));
    } finally {
      setBusy(false);
    }
  }

  async function saveEditedExpense(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!currentGroup || !editingExpenseId || !editingExpense) {
      return;
    }
    const lock = expenseEditLock.current;
    if (!lock) {
      setError(t('Die Bearbeitungssperre ist abgelaufen. Öffne die Ausgabe erneut.'));
      return;
    }
    const total = parseAmount(expenseAmount);
    if (total === null || total <= 0n) {
      setError(t('Gib einen positiven Betrag mit höchstens zwei Nachkommastellen ein.'));
      return;
    }
    const payerEntries = Object.entries(payerAmounts).map(([id, value]) => ({
      user_id: Number(id),
      amount: parseAmount(value) ?? -1n,
    }));
    const payer = payerEntries[0]?.user_id ?? Number(selectedPayerId);
    if (
      payerEntries.length === 0 ||
      payerEntries.some((entry) => entry.amount <= 0n) ||
      payerEntries.reduce((sum, entry) => sum + entry.amount, 0n) !== total
    ) {
      setError(t('Gesamtbetrag passt nicht zur Aufteilung.'));
      setErrorSection('payers');
      return;
    }
    const contributionByUser = new Map(payerEntries.map((entry) => [entry.user_id, entry.amount]));
    let participants: { user_id: number; amount: string }[] = [];
    const splitType = editingExpense.split_type === 'SETTLEMENT' ? 'SETTLEMENT' : expenseSplitType;
    if (splitType === 'SETTLEMENT') {
      const recipient = Number(editSettlementTo);
      if (!recipient || recipient === payer) {
        setError(t('Wähle die Person aus, die den Ausgleich erhält.'));
        return;
      }
      if (contributionByUser.has(recipient)) {
        setError(t('Die Person, die den Ausgleich erhält, kann nicht gleichzeitig Zahler sein.'));
        return;
      }
      participants = [
        ...payerEntries.map((entry) => ({
          user_id: entry.user_id,
          amount: entry.amount.toString(),
        })),
        { user_id: recipient, amount: (-total).toString() },
      ];
    } else {
      const allocationResult = calculateExpenseShares(
        total,
        splitType,
        members.map((member) => expenseSplitValues[String(member.id)] ?? ''),
      );
      if (!allocationResult.ok) {
        setError(t('Gesamtbetrag passt nicht zur Aufteilung.'));
        setErrorSection('split');
        return;
      }
      participants = buildExpenseParticipantBalances(
        members.map((member) => member.id),
        allocationResult.allocations,
        payerEntries,
        payer,
      );
    }
    setBusy(true);
    setError('');
    setErrorSection(null);
    try {
      const updateSeries = seriesEditMode;
      await api(
        `groups/${currentGroup.id}/expenses/${editingExpenseId}${updateSeries ? '/series' : ''}`,
        {
          method: 'PUT',
          headers: { 'X-SplitPro-Edit-Lock': lock.token },
          body: JSON.stringify({
            name: expenseName,
            currency: expenseCurrency,
            paid_by: payer,
            amount: total.toString(),
            payers: payerEntries.map((entry) => ({
              user_id: entry.user_id,
              amount: entry.amount.toString(),
            })),
            split_type: splitType,
            expense_date: expenseDate,
            ...(updateSeries || !editingExpense.repeat_interval
              ? {
                  repeat_interval: recurring ? repeatInterval : '',
                  next_repeat: recurring ? nextRepeat : '',
                }
              : {}),
            participants,
          }),
        },
      );
      const recurrenceStopped = updateSeries && !recurring;
      if (!updateSeries) {
        closeExpenseEditor();
      }
      setNotice(
        recurrenceStopped
          ? t(
              'Wiederholung beendet. Alle bisherigen Zahlungen bleiben erhalten; es werden keine neuen angelegt.',
            )
          : updateSeries
            ? t('Serie aktualisiert. Bisherige Zahlungen bleiben unverändert.')
            : t('Zahlung aktualisiert.'),
      );
      await refreshGroup(currentGroup.id, ['expenses', 'balances', 'my-balances', 'activity']);
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Zahlung konnte nicht gespeichert werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function deleteEditedExpense() {
    if (!currentGroup || !deleteExpenseId || !deletingExpense || !deleteComment.trim()) {
      return;
    }
    if (deletingExpense.repeat_interval) {
      setError(
        t(
          'Beende zuerst die Wiederholung und speichere. Danach kannst du diese einzelne Zahlung löschen.',
        ),
      );
      return;
    }
    setBusy(true);
    setError('');
    try {
      await api(`groups/${currentGroup.id}/expenses/${deleteExpenseId}`, {
        method: 'DELETE',
        headers: expenseEditLock.current
          ? { 'X-SplitPro-Edit-Lock': expenseEditLock.current.token }
          : undefined,
        body: JSON.stringify({ comment: deleteComment.trim() }),
      });
      closeExpenseEditor();
      setDeleteExpenseId(null);
      setPaymentAuditOpen(false);
      setSeriesEditMode(false);
      setDeleteComment('');
      setNotice(
        deletingExpense.recurring_id
          ? t('Zahlung gelöscht. Die übrigen Zahlungen der Serie bleiben bestehen.')
          : t('Zahlung gelöscht.'),
      );
      await refreshGroup(currentGroup.id, ['expenses', 'balances', 'my-balances', 'activity']);
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Zahlung konnte nicht gelöscht werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function exportData(format: 'xlsx' | 'json') {
    setExportMenuOpen(false);
    setBusy(true);
    setError('');
    try {
      const data = await api<SplitProExport>('export');
      const { blob, filename } =
        format === 'xlsx'
          ? await (await import('./excelExport')).createExcelFile(data)
          : {
              filename: 'splitpro-export.json',
              blob: new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }),
            };
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = filename;
      link.click();
      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
      setNotice(
        format === 'xlsx'
          ? t('Excel-Export erstellt. Belege sind als geschützte Links enthalten.')
          : t('JSON-Datenexport erstellt. Belege sind als geschützte Links enthalten.'),
      );
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Datenexport konnte nicht erstellt werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  function closeImporter() {
    setShowImportForm(false);
    const url = new URL(window.location.href);
    if (url.searchParams.has('splitpro_admin_import')) {
      url.searchParams.delete('splitpro_admin_import');
      window.history.replaceState(window.history.state, '', url);
    }
  }

  async function importSplitwise(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!window.splitproConfig.canImport || !importFile) {
      return;
    }
    const formData = new FormData();
    formData.set('file', importFile);
    formData.set('create_wordpress_users', createImportUsers ? '1' : '0');
    formData.set('selected_group_ids', JSON.stringify(selectedImportGroupIds));
    formData.set('allow_balance_mismatch', allowImportWithBalanceMismatch ? '1' : '0');
    formData.set(
      'repayment_person_map',
      JSON.stringify(
        Object.fromEntries(
          selectedImportGroupIds
            .filter((externalGroupId) => importRepaymentPersonMap[externalGroupId])
            .map((externalGroupId) => [externalGroupId, importRepaymentPersonMap[externalGroupId]]),
        ),
      ),
    );
    formData.set(
      'wordpress_user_map',
      JSON.stringify(
        Object.fromEntries(
          importPeopleForSelectedGroups.map((person) => [
            person.id,
            importMappings[person.id] ?? '0',
          ]),
        ),
      ),
    );
    formData.set(
      'person_display_names',
      JSON.stringify(
        Object.fromEntries(
          importPeopleForSelectedGroups
            .filter((person) => person.name_missing && (importPersonNames[person.id] ?? '').trim())
            .map((person) => [person.id, (importPersonNames[person.id] ?? '').trim()]),
        ),
      ),
    );
    setBusy(true);
    setError('');
    try {
      const result = await api<ImportResult>('import/splitwise', {
        method: 'POST',
        body: formData,
      });
      closeImporter();
      setImportFile(null);
      setImportPreview(null);
      setImportMappings({});
      setImportPersonNames({});
      setImportSelectedGroups({});
      setImportRepaymentPersonMap({});
      setGroupId(null);
      setNotice(
        t(
          'Import abgeschlossen: {0} Zahlungen, {1} Gruppen, {2} importierte Personen.{3}{4}{5}',
          result.expenses,
          result.groups,
          result.people,
          result.balance_adjustments > 0
            ? ` ${t('{0} Splitwise-Übertragssalden ergänzt.', result.balance_adjustments)}`
            : '',
          result.skipped_expenses > 0
            ? ` ${t(
                '{0} Zahlungen wegen nicht zugeordneter Gruppenmitglieder oder ungültiger Daten übersprungen.',
                result.skipped_expenses,
              )}`
            : '',
          result.wordpress_users_created > 0
            ? ` ${t('{0} Subscriber-Konten angelegt.', result.wordpress_users_created)}`
            : '',
        ),
      );
      await loadGroups();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : t('Splitwise-Import fehlgeschlagen.'));
    } finally {
      setBusy(false);
    }
  }

  async function previewSplitwiseImport(file: File | null) {
    setImportFile(file);
    setImportPreview(null);
    setImportMappings({});
    setImportPersonNames({});
    setImportSelectedGroups({});
    setImportRepaymentPersonMap({});
    setAllowImportWithBalanceMismatch(false);
    if (!file) {
      return;
    }
    const formData = new FormData();
    formData.set('file', file);
    setImportPreviewLoading(true);
    setError('');
    try {
      const preview = await api<ImportPreview>('import/splitwise/preview', {
        method: 'POST',
        body: formData,
      });
      setImportPreview(preview);
      setImportMappings(
        Object.fromEntries(
          preview.people.map((person) => [
            person.id,
            person.wordpress_user_id === null ? '0' : String(person.wordpress_user_id),
          ]),
        ),
      );
      setImportPersonNames(
        Object.fromEntries(
          preview.people
            .filter((person) => person.name_missing)
            .map((person) => [person.id, person.name]),
        ),
      );
      setImportSelectedGroups(Object.fromEntries(preview.groups.map((group) => [group.id, true])));
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : t('Backup-Vorschau konnte nicht geladen werden.'),
      );
    } finally {
      setImportPreviewLoading(false);
    }
  }

  async function mapImportRepaymentPerson(
    externalGroupId: string,
    sourceId: string,
    targetId: string,
  ) {
    const nextMap = { ...importRepaymentPersonMap };
    const groupMap = { ...(nextMap[externalGroupId] ?? {}) };
    if (targetId) {
      groupMap[sourceId] = targetId;
    } else {
      delete groupMap[sourceId];
    }
    if (Object.keys(groupMap).length) {
      nextMap[externalGroupId] = groupMap;
    } else {
      delete nextMap[externalGroupId];
    }
    setImportRepaymentPersonMap(nextMap);
    setAllowImportWithBalanceMismatch(false);
    if (!importFile) {
      return;
    }
    const formData = new FormData();
    formData.set('file', importFile);
    formData.set('repayment_person_map', JSON.stringify(nextMap));
    setImportPreviewLoading(true);
    setError('');
    try {
      setImportPreview(
        await api<ImportPreview>('import/splitwise/preview', {
          method: 'POST',
          body: formData,
        }),
      );
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : t('Saldenvorschau konnte nicht aktualisiert werden.'),
      );
    } finally {
      setImportPreviewLoading(false);
    }
  }

  async function addMember(knownMember?: Member): Promise<boolean> {
    if (!currentGroup) {
      return false;
    }
    setBusy(true);
    setError('');
    try {
      const result = await api<{ created_account: boolean }>(`groups/${currentGroup.id}/members`, {
        method: 'POST',
        body: JSON.stringify(
          knownMember
            ? { known_user_id: knownMember.id }
            : {
                wordpress_user_email: memberEmail,
                create_account: createWordPressAccount,
                display_name: inviteName,
              },
        ),
      });
      setMemberEmail('');
      setInviteName('');
      setNotice(
        result.created_account
          ? t(
              'Subscriber-Konto erstellt und zur Gruppe hinzugefügt. Sende den Passwortlink im WordPress-Admin.',
            )
          : t('Mitglied zur Gruppe hinzugefügt.'),
      );
      await refreshGroup(currentGroup.id, ['members', 'activity']);
      await queryClient.invalidateQueries({
        queryKey: ['group', currentGroup.id, 'known-members'],
      });
      return true;
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Mitglied konnte nicht hinzugefügt werden.'),
      );
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function removeMember(member: Member) {
    if (!currentGroup || !member.can_remove) {
      return;
    }
    if (!window.confirm(t('„{0}“ aus dieser Gruppe entfernen?', member.display_name))) {
      return;
    }
    setBusy(true);
    setError('');
    try {
      await api(`groups/${currentGroup.id}/members/${member.id}`, { method: 'DELETE' });
      setNotice(t('{0} wurde aus der Gruppe entfernt.', member.display_name));
      await refreshGroup(currentGroup.id, ['members', 'balances', 'my-balances']);
      await queryClient.invalidateQueries({ queryKey: ['my', 'balance-details'] });
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Mitglied konnte nicht entfernt werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function toggleGroupArchive() {
    if (!currentGroup) {
      return;
    }
    setBusy(true);
    setError('');
    try {
      if (currentGroup.archived_at) {
        await api(`groups/${currentGroup.id}/restore`, { method: 'POST' });
        setNotice(t('Gruppe wiederhergestellt.'));
      } else {
        await api(`groups/${currentGroup.id}`, { method: 'DELETE' });
        setNotice(t('Gruppe archiviert. Ihre Historie bleibt erhalten.'));
        setShowExpenseForm(false);
      }
      await loadGroups();
    } catch (reason) {
      setError(
        reason instanceof Error ? reason.message : t('Gruppenstatus konnte nicht geändert werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function saveGroupAvatar(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!currentGroup || groupAvatarDraft === null) {
      return;
    }
    const avatarText = groupAvatarDraft.trim().normalize().toUpperCase();
    if (!/^\p{L}{0,3}$/u.test(avatarText)) {
      setError(t('Das Gruppenkürzel darf aus bis zu drei Buchstaben bestehen.'));
      return;
    }
    setBusy(true);
    setError('');
    try {
      await api<Group>(`groups/${currentGroup.id}`, {
        method: 'PUT',
        body: JSON.stringify({ avatar_text: avatarText }),
      });
      await loadGroups();
      setGroupAvatarDraft(null);
      setNotice(
        avatarText ? t('Gruppenkürzel gespeichert.') : t('Automatisches Gruppenkürzel aktiviert.'),
      );
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : t('Das Gruppenkürzel konnte nicht gespeichert werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function saveGroupCurrency(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!currentGroup) {
      return;
    }
    const currency = groupCurrencyDraft.trim().toUpperCase();
    if (!/^[A-Z]{3}$/.test(currency)) {
      setError(t('Gib einen dreistelligen ISO-Währungscode ein.'));
      return;
    }
    setBusy(true);
    setError('');
    try {
      await api<Group>(`groups/${currentGroup.id}`, {
        method: 'PUT',
        body: JSON.stringify({ default_currency: currency }),
      });
      setShowCurrencyForm(false);
      setNotice(
        t('Gruppenwährung auf {0} gesetzt. Bestehende Zahlungen bleiben unverändert.', currency),
      );
      await loadGroups();
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : t('Gruppenwährung konnte nicht gespeichert werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function convertGroupExpenses(expense?: Expense) {
    if (!currentGroup || !exchangeRatesQuery.data) {
      return;
    }
    const { date, rates } = exchangeRatesQuery.data;
    const conversionScope = expense
      ? displayExpenseName(expense)
      : t('Alle Fremdwährungsbuchungen dieser Gruppe');
    const rate = expense && rates[expense.currency];
    const preview =
      expense && rate
        ? ` (${money(expense.amount, expense.currency)} → ${money(Math.round(Number(expense.amount) / Number(rate)), 'EUR')})`
        : '';
    if (
      !window.confirm(
        t('{0}{1} mit dem EZB-Kurs vom {2} in Euro umrechnen?', conversionScope, preview, date),
      )
    ) {
      return;
    }
    setBusy(true);
    setError('');
    try {
      const endpoint = expense
        ? `groups/${currentGroup.id}/expenses/${encodeURIComponent(expense.id)}/convert-to-eur`
        : `groups/${currentGroup.id}/expenses/convert-to-eur`;
      const result = await api<{ converted: number; skipped: number }>(endpoint, {
        method: 'POST',
        body: JSON.stringify({ rate_date: date }),
      });
      setNotice(
        (result.converted === 1
          ? t('1 Buchung in Euro umgerechnet.')
          : t('{0} Buchungen in Euro umgerechnet.', result.converted)) +
          (result.skipped > 0
            ? ' ' + t('{0} verknüpfte Umschuldungsbuchungen übersprungen.', result.skipped)
            : ''),
      );
      await Promise.all([
        refreshGroup(currentGroup.id, ['expenses', 'balances', 'activity', 'my-balances']),
        queryClient.invalidateQueries({ queryKey: ['group', currentGroup.id, 'expense-detail'] }),
        queryClient.invalidateQueries({ queryKey: ['my', 'activity'] }),
        queryClient.invalidateQueries({ queryKey: ['my', 'balance-details'] }),
      ]);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : t('Die Umrechnung ist fehlgeschlagen.'));
    } finally {
      setBusy(false);
    }
  }

  function settleBalance(balance: Balance, balanceGroupId = currentGroup?.id ?? null) {
    if (balanceGroupId === null) {
      return;
    }
    const rawAmount = BigInt(balance.amount);
    const amount = rawAmount < 0n ? -rawAmount : rawAmount;
    const defaultPayerId = rawAmount > 0n ? balance.friend_id : balance.user_id;
    const recipientId = rawAmount > 0n ? balance.user_id : balance.friend_id;
    setError('');
    setGroupBalanceDialogOpen(false);
    setGroupBalanceMemberId(null);
    setSettlementGroupId(balanceGroupId);
    setSettlementBalance(balance);
    setSettlementCurrency(balance.currency);
    setSettlementDate(todayForDateInput());
    setSettlementPayerId(defaultPayerId);
    setSettlementRecipientId(recipientId);
    setSettlementAmount(`${amount / 100n},${String(amount % 100n).padStart(2, '0')}`);
    setSettlementComment('');
  }

  function settlePersonalBalance(detail: PersonalBalanceDetail) {
    const amount = BigInt(detail.amount);
    setGroupId(detail.group_id);
    setBalanceDetailMetric(null);
    settleBalance(
      {
        user_id: String(window.splitproConfig.currentUserId),
        friend_id: String(detail.person_id),
        currency: detail.currency,
        amount: (detail.direction === 'owe' ? -amount : amount).toString(),
      },
      detail.group_id,
    );
  }

  async function saveSettlement(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (settlementGroupId === null || !settlementBalance) {
      return;
    }
    const payer = Number(settlementPayerId);
    const creditorId = Number(settlementRecipientId);
    const groupMemberIds = new Set(settlementMembers.map((member) => member.id));
    if (
      !Number.isInteger(payer) ||
      !Number.isInteger(creditorId) ||
      payer === creditorId ||
      !groupMemberIds.has(payer) ||
      !groupMemberIds.has(creditorId)
    ) {
      setError(t('Bitte wähle zwei verschiedene Mitglieder dieser Gruppe.'));
      return;
    }
    const amount = parseAmount(settlementAmount);
    if (amount === null || amount <= 0n) {
      setError(t('Bitte gib einen gültigen Betrag größer als 0 ein.'));
      return;
    }
    const payerName = settlementMemberNames.get(payer) ?? t('Mitglied {0}', payer);
    const creditorName = settlementMemberNames.get(creditorId) ?? t('Mitglied {0}', creditorId);
    setBusy(true);
    setError('');
    try {
      await api(`groups/${settlementGroupId}/expenses`, {
        method: 'POST',
        body: JSON.stringify({
          name: t('Ausgleich: {0} an {1}', payerName, creditorName),
          currency: settlementCurrency,
          settlement_currency: settlementBalance.currency,
          expense_date: settlementDate,
          rate_date:
            settlementCurrency === settlementBalance.currency
              ? undefined
              : exchangeRatesQuery.data?.date,
          split_type: 'SETTLEMENT',
          paid_by: payer,
          amount: amount.toString(),
          comment: settlementComment.trim(),
          participants: [
            { user_id: payer, amount: amount.toString() },
            { user_id: creditorId, amount: (-amount).toString() },
          ],
        }),
      });
      setNotice(t('Ausgleich gespeichert.'));
      setSettlementBalance(null);
      setSettlementGroupId(null);
      await refreshGroup(settlementGroupId, [
        'expenses',
        'balances',
        'my-balances',
        ...(settlementComment.trim() ? ['comments' as const] : []),
      ]);
    } catch (reason) {
      setError(
        reason instanceof Error
          ? reason.message
          : t('Der Ausgleich konnte nicht gespeichert werden.'),
      );
    } finally {
      setBusy(false);
    }
  }

  async function transferGroupBalance() {
    const targetGroup = groups.find((group) => group.id === transferTargetGroupId);
    if (!currentGroup || !targetGroup) {
      return;
    }
    setBusy(true);
    setError('');
    setNotice('');
    try {
      const result = await api<{ transferred_balances: number }>(
        `groups/${currentGroup.id}/transfer-balance`,
        {
          method: 'POST',
          body: JSON.stringify({ target_group_id: targetGroup.id }),
        },
      );
      setTransferTargetGroupId(null);
      setNotice(
        t(
          'Umschuldung nach „{0}“ gespeichert. {1} Salden übertragen; persönliche Gesamtbilanzen bleiben gleich.',
          targetGroup.name,
          result.transferred_balances,
        ),
      );
      await Promise.all([
        loadGroups(),
        queryClient.invalidateQueries({ queryKey: ['group'] }),
        queryClient.invalidateQueries({ queryKey: ['my', 'balance-details'] }),
      ]);
    } catch (reason) {
      const status = errorStatus(reason);
      if (status === 401) {
        setError(t('Bitte melde dich erneut an.'));
      } else if (status === 403) {
        setError(t('Du musst Mitglied beider Gruppen sein.'));
      } else {
        setError(reason instanceof Error ? reason.message : t('Umschuldung fehlgeschlagen.'));
      }
    } finally {
      setBusy(false);
    }
  }

  const groupBalanceContent = (
    <>
      {transferableTargetsQuery.data && transferableTargetsQuery.data.length > 0 && (
        <div
          className="balance-transfer-actions"
          aria-label={t('Salden in andere Gruppe übertragen')}
        >
          {transferableTargetsQuery.data.map((target) => (
            <button
              className="secondary-button"
              key={target.id}
              type="button"
              disabled={busy}
              onClick={() => {
                setGroupBalanceDialogOpen(false);
                setTransferTargetGroupId(target.id);
              }}
            >
              {t('Umschulden in Gruppe:')} {target.name}
            </button>
          ))}
        </div>
      )}
      {balancesQuery.isLoading || membersQuery.isLoading ? (
        <div className="panel-loading" role="status" aria-label={t('Gruppenbilanz wird geladen')}>
          <span />
          <span />
        </div>
      ) : simplifiedBalances.length === 0 ? (
        <p className="empty-state">{t('Alles ausgeglichen.')}</p>
      ) : (
        <ul className="group-balance-list">
          {groupBalanceSummaries.map(({ member, balances: memberBalances }) => (
            <li key={member.id}>
              <button
                className="group-balance-row"
                type="button"
                onClick={() => setGroupBalanceMemberId(member.id)}
                aria-label={t(
                  '{0}: {1}. Details ansehen.',
                  member.display_name,
                  memberBalances.length === 0
                    ? t('quitt')
                    : memberBalances
                        .map(
                          ([currency, amount]) =>
                            `${amount > 0n ? t('bekommt') : t('schuldet')} ${money(amount > 0n ? amount : -amount, currency)}`,
                        )
                        .join(', '),
                )}
              >
                <span className="group-balance-member-name">{member.display_name}</span>
                <span className="group-balance-member-values">
                  {memberBalances.length === 0 ? (
                    <span className="group-balance-zero">{t('Quitt')}</span>
                  ) : (
                    memberBalances.map(([currency, amount]) => (
                      <span key={currency}>
                        {amount > 0n ? t('bekommt') : t('schuldet')}{' '}
                        <span className={amount > 0n ? 'balance-credit' : 'balance-debit'}>
                          {money(amount > 0n ? amount : -amount, currency)}
                        </span>
                      </span>
                    ))
                  )}
                </span>
                <span className="group-balance-chevron" aria-hidden="true">
                  ›
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </>
  );

  if (loading) {
    return <main className="screen-message">{t('SplitPro wird geladen …')}</main>;
  }
  if (isSignedOut) {
    return (
      <main className="screen-message auth-message">
        <div className="brand-mark">S</div>
        <h1>{t('Melde dich bei WordPress an')}</h1>
        <p>
          {t(
            'Wähle bei WordPress „Angemeldet bleiben“, um die Web-App länger ohne erneute Anmeldung zu nutzen.',
          )}
        </p>
        <a className="primary-button" href={window.splitproConfig.loginUrl}>
          {t('Bei WordPress anmelden')}
        </a>
      </main>
    );
  }

  return (
    <main className="app-shell" data-theme={activeTheme}>
      <header className="topbar">
        <a
          className="brand"
          href={window.splitproConfig.appUrl}
          aria-label={t('SplitPro Startseite')}
          onClick={(event) => {
            event.preventDefault();
            closeImporter();
            setGroupId(null);
            setMobileView('overview');
            setNotice('');
          }}
        >
          <span className="brand-mark">S</span>
          <span>SplitPro</span>
        </a>
        <div className="topbar-actions">
          <button
            className="export-button desktop-action"
            onClick={() => setExportMenuOpen(true)}
            disabled={busy}
          >
            {t('Daten exportieren')}
          </button>
          <button
            className="theme-toggle"
            type="button"
            aria-label={isDarkTheme ? t('Hellmodus aktivieren') : t('Dunkelmodus aktivieren')}
            aria-pressed={isDarkTheme}
            title={isDarkTheme ? t('Hellmodus aktivieren') : t('Dunkelmodus aktivieren')}
            onClick={() => {
              const nextTheme = isDarkTheme ? 'light' : 'dark';
              try {
                window.localStorage.setItem('splitpro-color-theme', nextTheme);
              } catch {
                // The in-memory preference still works when browser storage is unavailable.
              }
              setThemeMode(nextTheme);
            }}
          >
            {isDarkTheme ? (
              <svg aria-hidden="true" viewBox="0 0 24 24">
                <circle cx="12" cy="12" r="4" />
                <path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42" />
              </svg>
            ) : (
              <svg aria-hidden="true" viewBox="0 0 24 24">
                <path d="M20.2 15.3A8.5 8.5 0 0 1 8.7 3.8 8.7 8.7 0 1 0 20.2 15.3Z" />
              </svg>
            )}
          </button>
          <div className="mobile-actions">
            <button
              className="mobile-actions-toggle"
              type="button"
              aria-label={
                mobileActionsOpen ? t('Weitere Aktionen schließen') : t('Weitere Aktionen öffnen')
              }
              aria-expanded={mobileActionsOpen}
              aria-controls="mobile-actions-menu"
              onClick={() => setMobileActionsOpen((open) => !open)}
            >
              <svg aria-hidden="true" viewBox="0 0 24 24">
                <circle cx="5" cy="12" r="1" />
                <circle cx="12" cy="12" r="1" />
                <circle cx="19" cy="12" r="1" />
              </svg>
            </button>
            {mobileActionsOpen && (
              <div
                className="mobile-actions-menu"
                id="mobile-actions-menu"
                role="group"
                aria-label={t('Weitere Aktionen')}
              >
                <button
                  type="button"
                  onClick={() => {
                    setMobileActionsOpen(false);
                    setExportMenuOpen(true);
                  }}
                  disabled={busy}
                >
                  {t('Daten exportieren')}
                </button>
                <a href={window.splitproConfig.accountUrl}>{t('WordPress-Konto')}</a>
              </div>
            )}
          </div>
          <a
            className="account-label"
            href={window.splitproConfig.accountUrl}
            aria-label={t('WordPress-Konto öffnen')}
          >
            {t('WordPress-Konto')}
          </a>
        </div>
      </header>
      {showIosHomeScreenInstallHint() && !installHintDismissed && (
        <aside
          className="ios-install-hint"
          aria-label={t('SplitPro auf dem Home-Bildschirm installieren')}
        >
          <span>
            <strong>{t('Als App installieren')}</strong>{' '}
            {t('· Safari: Teilen → Zum Home-Bildschirm')}
          </span>
          <button
            type="button"
            aria-label={t('Installationshinweis schließen')}
            onClick={() => {
              setInstallHintDismissed(true);
              try {
                window.localStorage.setItem('splitpro-install-hint-dismissed', '1');
              } catch {
                // The hint stays dismissed for the current session.
              }
            }}
          >
            <CloseIcon />
          </button>
        </aside>
      )}
      <div className={`workspace ${mobileView === 'overview' ? 'mobile-overview' : ''}`}>
        {mobileView === 'overview' && (
          <section
            className="personal-balance-strip"
            aria-label={t('Gesamtbilanz über alle Gruppen')}
          >
            {personalBalanceMetrics.map((metric) => (
              <button
                className="overall-balance-metric"
                key={metric.label}
                type="button"
                aria-haspopup="dialog"
                aria-label={t('{0}: Bilanzdetails öffnen', t(metric.label))}
                disabled={myGroupBalancesQuery.isLoading || myGroupBalancesQuery.isError}
                onClick={() => setBalanceDetailMetric(metric.label)}
              >
                <span>
                  <span className="overall-balance-label-desktop">{t(metric.label)}</span>
                  <span className="overall-balance-label-mobile">
                    {metric.label === 'Gesamtbilanz'
                      ? t('Bilanz')
                      : t(metric.label)
                          .replace(/^(Du|You|Vous|On vous) /, '')
                          .replace(/^./, (letter) => letter.toLocaleUpperCase(locale))}
                  </span>
                </span>
                {myGroupBalancesQuery.isLoading ? (
                  <strong aria-label={t('{0} wird geladen', t(metric.label))}>…</strong>
                ) : myGroupBalancesQuery.isError ? (
                  <strong aria-label={t('{0} nicht verfügbar', t(metric.label))}>—</strong>
                ) : (
                  <div className="overall-balance-values">
                    {personalBalanceByCurrency.map(([currency, totals]) => {
                      const amount = metric.amount(totals.credit, totals.debt);
                      const absoluteAmount = amount < 0n ? -amount : amount;
                      const amountClass =
                        metric.className === 'overall-net'
                          ? amount > 0n
                            ? 'balance-credit'
                            : amount < 0n
                              ? 'balance-debit'
                              : 'group-balance-zero'
                          : amount === 0n
                            ? 'group-balance-zero'
                            : metric.className;
                      return (
                        <strong className={amountClass} key={currency}>
                          {metric.signed && amount > 0n ? '+' : ''}
                          {metric.signed && amount < 0n ? '−' : ''}
                          {money(absoluteAmount, currency)}
                        </strong>
                      );
                    })}
                  </div>
                )}
              </button>
            ))}
          </section>
        )}
        <aside className="sidebar" data-expanded={groupListExpanded}>
          <PanelToggle
            label={t('Gruppen')}
            controls="compact-group-list"
            expanded={groupListExpanded}
            onClick={() => setGroupListExpanded((expanded) => !expanded)}
          />
          <div className="compact-panel-body" id="compact-group-list">
            <div className="section-heading">
              <h2>{t('Gruppen')}</h2>
              <button
                className="icon-button"
                onClick={() => setShowGroupForm((open) => !open)}
                aria-label={t('Gruppe erstellen')}
              >
                <svg aria-hidden="true" viewBox="0 0 24 24">
                  <path d="M12 5v14M5 12h14" />
                </svg>
              </button>
            </div>
            {showGroupForm && (
              <form className="compact-form" onSubmit={createGroup}>
                <label htmlFor="group-name">{t('Gruppenname')}</label>
                <input
                  id="group-name"
                  value={groupName}
                  onChange={(event) => setGroupName(event.target.value)}
                  maxLength={191}
                  required
                />
                <button className="primary-button" disabled={busy}>
                  {t('Gruppe erstellen')}
                </button>
              </form>
            )}
            {settledGroups.length > 0 && (
              <button
                className="settled-groups-toggle"
                type="button"
                aria-expanded={showSettledGroups}
                aria-controls="splitpro-group-navigation"
                onClick={() => setShowSettledGroups((shown) => !shown)}
              >
                {showSettledGroups
                  ? t('Ausgeglichene ausblenden')
                  : t('Ausgeglichene anzeigen ({0})', settledGroups.length)}
              </button>
            )}
            <nav
              className="group-list"
              id="splitpro-group-navigation"
              aria-label={t('Deine Gruppen')}
            >
              {navigationGroups.map((group) => {
                const personalBalances = groupBalancesById.get(group.id) ?? [];
                return (
                  <button
                    key={group.id}
                    className={`group-option ${group.id === selectedGroupId ? 'selected' : ''}`}
                    aria-pressed={group.id === selectedGroupId}
                    onPointerDown={() => prefetchGroup(group.id)}
                    onFocus={() => prefetchGroup(group.id)}
                    onClick={() => openGroup(group.id)}
                  >
                    <span className="group-option-main">
                      <span className="group-avatar" aria-hidden="true">
                        {group.avatar_text || automaticGroupAvatar(group.name)}
                      </span>
                      <span className="group-option-copy">
                        <strong>{group.name}</strong>
                        {(group.is_fallback || group.archived_at) && (
                          <small>
                            {group.is_fallback ? t('Einzelzahlungen') : t('Archiviert')}
                          </small>
                        )}
                      </span>
                    </span>
                    <span className="group-balance-summary" aria-label={t('Dein Gruppensaldo')}>
                      {myGroupBalancesQuery.isLoading ? (
                        t('Saldo …')
                      ) : myGroupBalancesQuery.isError ? (
                        t('Saldo nicht verfügbar')
                      ) : personalBalances.length === 0 && group.is_fallback ? (
                        <span className="group-balance-zero">{t('Ausgeglichen')}</span>
                      ) : personalBalances.length === 0 ? (
                        <span className="group-balance-zero">+0,00</span>
                      ) : (
                        personalBalances.map((balance, index) => {
                          const amount = BigInt(balance.amount);
                          return (
                            <span key={balance.currency}>
                              {index > 0 && ' · '}
                              <span
                                className={
                                  amount > 0n
                                    ? 'balance-credit'
                                    : amount < 0n
                                      ? 'balance-debit'
                                      : 'group-balance-zero'
                                }
                              >
                                {amount > 0n ? '+' : amount < 0n ? '−' : '+'}
                                {money(amount > 0n ? amount : -amount, balance.currency)}
                              </span>
                            </span>
                          );
                        })
                      )}
                    </span>
                  </button>
                );
              })}
              {navigationGroups.length === 0 && (
                <p className="muted group-list-empty">{t('Alle Gruppen sind ausgeglichen.')}</p>
              )}
            </nav>
            {groups.length === 0 && (
              <p className="muted sidebar-empty">{t('Erstelle deine erste Gruppe.')}</p>
            )}
            {groups.length > 0 && (
              <button
                className="primary-button mobile-home-add"
                type="button"
                onClick={openExpenseForm}
                disabled={Boolean(currentGroup?.archived_at)}
              >
                <svg className="button-icon" aria-hidden="true" viewBox="0 0 24 24">
                  <path d="M12 5v14M5 12h14" />
                </svg>
                <span className="mobile-home-add-copy">{t('Ausgabe erfassen')}</span>
              </button>
            )}
          </div>
        </aside>

        {mobileView === 'overview' && <GlobalActivity groups={groups} onOpenGroup={openGroup} />}
        <section className="content" aria-live="polite">
          {showImportForm && window.splitproConfig.canImport && (
            <section className="panel import-panel" aria-label={t('Splitwise-Import')}>
              <div className="panel-heading">
                <div>
                  <span className="eyebrow">{t('ADMINISTRATOR')}</span>
                  <h2>{t('Splitwise-Backup importieren')}</h2>
                </div>
                <button
                  className="text-button"
                  type="button"
                  onClick={closeImporter}
                  disabled={busy}
                >
                  {t('Schließen')}
                </button>
              </div>
              <form className="import-form" onSubmit={importSplitwise}>
                <label htmlFor="splitwise-import-file">
                  {t('Backup-Datei (JSON, maximal 20 MB)')}
                </label>
                <input
                  id="splitwise-import-file"
                  type="file"
                  accept="application/json,.json"
                  onChange={(event) => void previewSplitwiseImport(event.target.files?.[0] ?? null)}
                  required
                />
                {importPreviewLoading && <p role="status">{t('Personen werden geladen …')}</p>}
                {importPreview && (
                  <fieldset className="import-mapping-list">
                    <legend>
                      {t('Gruppen importieren (')}
                      {
                        importPreview.groups.filter((group) => importSelectedGroups[group.id])
                          .length
                      }
                      /{importPreview.groups.length})
                    </legend>
                    <div className="import-select-actions">
                      <button
                        className="text-button"
                        type="button"
                        onClick={() => {
                          setImportSelectedGroups(
                            Object.fromEntries(
                              importPreview.groups.map((group) => [group.id, true]),
                            ),
                          );
                          setAllowImportWithBalanceMismatch(false);
                        }}
                      >
                        {t('Alle')}
                      </button>
                      <button
                        className="text-button"
                        type="button"
                        onClick={() => {
                          setImportSelectedGroups(
                            Object.fromEntries(
                              importPreview.groups.map((group) => [group.id, false]),
                            ),
                          );
                          setAllowImportWithBalanceMismatch(false);
                        }}
                      >
                        {t('Keine')}
                      </button>
                    </div>
                    {importPreview.groups.length === 0 && <p>{t('Keine Gruppen im Backup.')}</p>}
                    {importPreview.groups.map((group) => (
                      <div className="import-group-card" key={group.id}>
                        <label className="import-group-row">
                          <input
                            type="checkbox"
                            aria-label={group.name}
                            checked={Boolean(importSelectedGroups[group.id])}
                            onChange={(event) => {
                              setImportSelectedGroups((current) => ({
                                ...current,
                                [group.id]: event.target.checked,
                              }));
                              setAllowImportWithBalanceMismatch(false);
                            }}
                          />
                          <span>{group.name}</span>
                          <small>
                            {group.settlement_status === 'settled'
                              ? t('Quitt')
                              : group.settlement_status === 'open'
                                ? t('Offen')
                                : t('Status unbekannt')}
                            {' · '}
                            {group.expense_count} {t('Zahlungen')}
                          </small>
                        </label>
                        {importSelectedGroups[group.id] && (
                          <details className="import-balance-audit">
                            <summary>
                              <strong
                                className={
                                  group.balance_audit.matches === true
                                    ? 'balance-credit'
                                    : 'balance-debit'
                                }
                              >
                                {group.balance_audit.matches === true
                                  ? t('Salden stimmen')
                                  : group.balance_audit.matches === false
                                    ? t('Saldenabweichung')
                                    : t('Quellsaldo unbekannt')}
                              </strong>
                              <span>{t('Salden prüfen')}</span>
                            </summary>
                            <div className="import-balance-audit-body">
                              <div className="import-balance-audit-heading">
                                <span>{t('Mitglied')}</span>
                                <span>{t('Quelle')}</span>
                                <span>{t('Import')}</span>
                              </div>
                              {group.balance_audit.members.map((member) => {
                                const currencies = Array.from(
                                  new Set([
                                    ...member.source_balances.map((balance) => balance.currency),
                                    ...member.import_balances.map((balance) => balance.currency),
                                  ]),
                                ).sort();
                                return (
                                  <div className="import-balance-audit-member" key={member.id}>
                                    <strong>{member.name}</strong>
                                    <span>
                                      {currencies.length === 0
                                        ? '—'
                                        : currencies.map((currency) => {
                                            const amount =
                                              member.source_balances.find(
                                                (balance) => balance.currency === currency,
                                              )?.amount ?? '0';
                                            return (
                                              <span
                                                className={
                                                  BigInt(amount) > 0n
                                                    ? 'balance-credit'
                                                    : BigInt(amount) < 0n
                                                      ? 'balance-debit'
                                                      : 'group-balance-zero'
                                                }
                                                key={currency}
                                              >
                                                {money(amount, currency)}
                                              </span>
                                            );
                                          })}
                                    </span>
                                    <span>
                                      {currencies.length === 0
                                        ? '—'
                                        : currencies.map((currency) => {
                                            const amount =
                                              member.import_balances.find(
                                                (balance) => balance.currency === currency,
                                              )?.amount ?? '0';
                                            return (
                                              <span
                                                className={
                                                  BigInt(amount) > 0n
                                                    ? 'balance-credit'
                                                    : BigInt(amount) < 0n
                                                      ? 'balance-debit'
                                                      : 'group-balance-zero'
                                                }
                                                key={currency}
                                              >
                                                {money(amount, currency)}
                                              </span>
                                            );
                                          })}
                                    </span>
                                  </div>
                                );
                              })}
                              {group.balance_audit.skipped_expenses > 0 && (
                                <p role="note">
                                  {group.balance_audit.skipped_expenses}{' '}
                                  {t(
                                    'Zahlung(en) werden übersprungen, weil Beteiligte fehlen oder die Daten ungültig sind.',
                                  )}
                                </p>
                              )}
                              {group.balance_audit.opening_balance_transfer_count > 0 && (
                                <p className="import-opening-balance" role="note">
                                  {t(
                                    'Fehlender Altbestand aus dem Splitwise-Gruppensaldo wird vor der ersten Ausgabe als',
                                  )}{' '}
                                  {group.balance_audit.opening_balance_transfer_count}{' '}
                                  {t('Übertragssaldo-')}
                                  {group.balance_audit.opening_balance_transfer_count === 1
                                    ? t('Buchung')
                                    : t('Buchungen')}{' '}
                                  {t('ergänzt')}
                                  {Object.entries(
                                    group.balance_audit.opening_balance_transfer_totals,
                                  )
                                    .map(([currency, amount]) => ` (${money(amount, currency)})`)
                                    .join('')}
                                  .
                                </p>
                              )}
                              {!group.balance_audit.opening_balance_snapshot_valid && (
                                <p role="alert">
                                  {t(
                                    'Der Splitwise-Übertragssaldo konnte nicht geprüft werden. Diese Gruppe wird nicht importiert.',
                                  )}
                                </p>
                              )}
                              {group.balance_audit.unknown_participant_ids.length > 0 && (
                                <div
                                  className="import-unknown-participants"
                                  role="group"
                                  aria-label={t(
                                    'Nicht zugeordnete Rückzahlungs-IDs in {0}',
                                    group.name,
                                  )}
                                >
                                  <p role="note">
                                    {t(
                                      'Diese IDs kommen in Zahlungen der Gruppe vor, sind aber keine aktuellen Mitglieder. Sie werden als historische Beteiligte importiert, ohne der Gruppe beizutreten. Ordne sie einem Mitglied zu, wenn es dieselbe Person ist.',
                                    )}
                                  </p>
                                  {group.balance_audit.unknown_participant_ids.map((id) => (
                                    <label key={id}>
                                      <span>
                                        {t('Splitwise-ID')} {id}
                                      </span>
                                      <select
                                        aria-label={t(
                                          'Splitwise-ID {0} in {1} zuordnen',
                                          id,
                                          group.name,
                                        )}
                                        value={importRepaymentPersonMap[group.id]?.[id] ?? ''}
                                        onChange={(event) =>
                                          void mapImportRepaymentPerson(
                                            group.id,
                                            id,
                                            event.target.value,
                                          )
                                        }
                                      >
                                        <option value="">{t('Separate historische Person')}</option>
                                        {group.balance_audit.members.map((member) => (
                                          <option value={member.id} key={member.id}>
                                            {member.name}
                                          </option>
                                        ))}
                                      </select>
                                    </label>
                                  ))}
                                </div>
                              )}
                            </div>
                          </details>
                        )}
                      </div>
                    ))}
                  </fieldset>
                )}
                {selectedGroupsHaveBalanceMismatch && (
                  <label className="import-balance-override">
                    <input
                      type="checkbox"
                      checked={allowImportWithBalanceMismatch}
                      onChange={(event) => setAllowImportWithBalanceMismatch(event.target.checked)}
                    />
                    <span>
                      <strong>{t('Salden weichen ab oder sind unbekannt.')}</strong>{' '}
                      {t('Abweichung geprüft — trotzdem importieren.')}
                    </span>
                  </label>
                )}
                {importPreview && (
                  <fieldset className="import-mapping-list">
                    <legend>
                      {t('Personen in ausgewählten Gruppen (')}
                      {importPeopleForSelectedGroups.length})
                    </legend>
                    {importPeopleForSelectedGroups.map((person) => (
                      <div className="import-mapping-row" key={person.id}>
                        <div className="import-person-label">
                          <strong>{person.name}</strong>
                          <small>{person.email || t('Splitwise-ID {0}', person.id)}</small>
                          {person.name_missing && (
                            <label className="import-person-name-edit">
                              {t('Anzeigename')}
                              <input
                                type="text"
                                value={importPersonNames[person.id] ?? ''}
                                onChange={(event) =>
                                  setImportPersonNames((current) => ({
                                    ...current,
                                    [person.id]: event.target.value,
                                  }))
                                }
                                maxLength={191}
                                placeholder={t('Name für diese Person')}
                              />
                            </label>
                          )}
                        </div>
                        <label className="screen-reader-text" htmlFor={`import-map-${person.id}`}>
                          {t('WordPress-Konto für')} {person.name}
                        </label>
                        <select
                          id={`import-map-${person.id}`}
                          value={importMappings[person.id] ?? '0'}
                          onChange={(event) =>
                            setImportMappings((current) => ({
                              ...current,
                              [person.id]: event.target.value,
                            }))
                          }
                        >
                          <option value="0">{t('Als importierte Person belassen')}</option>
                          {importPreview.wordpress_users.map((user) => (
                            <option value={user.id} key={user.id}>
                              {user.display_name} ({user.email})
                            </option>
                          ))}
                        </select>
                      </div>
                    ))}
                  </fieldset>
                )}
                <label className="account-create-toggle">
                  <input
                    type="checkbox"
                    checked={createImportUsers}
                    onChange={(event) => setCreateImportUsers(event.target.checked)}
                  />
                  {t('Subscriber-Konten für Personen mit gültiger E-Mail anlegen')}
                </label>
                <p className="form-hint">
                  {t(
                    'Zuordnungen bleiben für spätere Backups gespeichert. Erneute Importe ergänzen neue Zahlungen anhand ihrer Splitwise-ID ohne Duplikate.',
                  )}
                </p>
                <button
                  className="primary-button"
                  disabled={
                    busy ||
                    importPreviewLoading ||
                    !importFile ||
                    !importPreview ||
                    selectedImportGroupIds.length === 0 ||
                    selectedGroupsHaveInvalidBalanceSnapshot ||
                    (selectedGroupsHaveBalanceMismatch && !allowImportWithBalanceMismatch)
                  }
                >
                  {busy ? t('Import läuft …') : t('Backup importieren')}
                </button>
              </form>
            </section>
          )}
          {visibleError && !showExpenseForm && !editingExpense && (
            <div className="notice error-notice notice-dismissible" role="alert">
              <span>{visibleError}</span>
              <button
                type="button"
                onClick={() => setError('')}
                aria-label={t('Meldung schließen')}
              >
                <CloseIcon />
              </button>
            </div>
          )}
          {notice && (
            <div
              className="notice success-notice notice-dismissible"
              role="status"
              aria-live="polite"
            >
              <span>{notice}</span>
              <button
                type="button"
                onClick={() => setNotice('')}
                aria-label={t('Meldung schließen')}
              >
                <CloseIcon />
              </button>
            </div>
          )}
          {!currentGroup ? (
            <section className="welcome-card">
              <span className="eyebrow">{t('GEMEINSAM ABRECHNEN')}</span>
              <h1>{t('Deine Ausgaben, klar geteilt.')}</h1>
              <p>
                {t(
                  'Erstelle eine Gruppe, lade WordPress-Mitglieder ein und trage gemeinsame Zahlungen ein.',
                )}
              </p>
              <button className="primary-button" onClick={() => setShowGroupForm(true)}>
                {t('Gruppe erstellen')}
              </button>
            </section>
          ) : (
            <>
              <button
                className="mobile-back-button"
                type="button"
                onClick={() => setMobileView('overview')}
              >
                <svg aria-hidden="true" viewBox="0 0 24 24">
                  <path d="m15 18-6-6 6-6M9 12h11" />
                </svg>
                {t('Gruppen')}
              </button>
              <div className="page-heading">
                <div>
                  <h1>{showGroupSettingsMenu ? t('Gruppeneinstellungen') : currentGroup.name}</h1>
                  <div className="group-heading-meta">
                    <p>
                      {showGroupSettingsMenu
                        ? currentGroup.name
                        : currentGroup.is_fallback
                          ? t(
                              '{0} {1} · Einzelzahlungen',
                              members.length,
                              members.length === 1 ? t('Person') : t('Personen'),
                            )
                          : `${members.length} ${members.length === 1 ? t('Mitglied') : t('Mitglieder')}`}
                    </p>
                    {!showGroupSettingsMenu && (
                      <span className="own-balance-inline">
                        <span>{t('Meine Bilanz')}</span>
                        {ownBalanceValue}
                      </span>
                    )}
                  </div>
                </div>
                <div className="group-actions">
                  {!showGroupSettingsMenu &&
                    !currentGroup.archived_at &&
                    personalGroupSettlement && (
                      <button
                        className="secondary-button group-settlement-button"
                        type="button"
                        onClick={() => settleBalance(personalGroupSettlement)}
                      >
                        {t('Schulden begleichen')}
                      </button>
                    )}
                  {!currentGroup.is_fallback && currentGroup.can_manage && (
                    <button
                      className="secondary-button"
                      type="button"
                      aria-expanded={showGroupSettingsMenu}
                      onClick={() => {
                        setShowGroupSettingsMenu((open) => !open);
                        setGroupAvatarDraft(null);
                        setShowCurrencyForm(false);
                      }}
                    >
                      {showGroupSettingsMenu ? t('Zurück zur Gruppe') : t('Einstellungen')}
                    </button>
                  )}
                  {!showGroupSettingsMenu && (
                    <button
                      className="primary-button add-button"
                      onClick={openExpenseForm}
                      disabled={Boolean(currentGroup.archived_at) || membersQuery.isLoading}
                    >
                      <svg className="button-icon" aria-hidden="true" viewBox="0 0 24 24">
                        <path d="M12 5v14M5 12h14" />
                      </svg>
                      <span>{t('Ausgabe erfassen')}</span>
                    </button>
                  )}
                </div>
              </div>
              {showGroupSettingsMenu && (
                <section className="panel member-panel group-settings-members">
                  <div className="panel-heading">
                    <h2>{t('Mitglieder')}</h2>
                  </div>
                  {membersQuery.isLoading ? (
                    <p className="empty-state" role="status">
                      {t('Gruppenmitglieder werden geladen …')}
                    </p>
                  ) : (
                    <div className="member-list">
                      {members.map((member) => (
                        <div className="member-chip" key={member.id}>
                          <span className="member-avatar" aria-hidden="true">
                            {member.display_name.slice(0, 1).toUpperCase()}
                          </span>
                          <span>{member.display_name}</span>
                          {currentGroup.can_manage && member.can_remove && (
                            <button
                              className="member-remove-button"
                              type="button"
                              aria-label={t('{0} aus der Gruppe entfernen', member.display_name)}
                              title={t('Mitglied entfernen')}
                              onClick={() => void removeMember(member)}
                              disabled={busy}
                            >
                              <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                <path d="m7 7 10 10M17 7 7 17" />
                              </svg>
                            </button>
                          )}
                        </div>
                      ))}
                    </div>
                  )}
                  {currentGroup.is_fallback && (
                    <p className="fallback-group-note">
                      {t('Einzelzahlungen mit Personen außerhalb deiner Gruppen.')}
                    </p>
                  )}
                  {currentGroup.can_manage && !currentGroup.archived_at && (
                    <>
                      <KnownMemberPicker
                        key={currentGroup.id}
                        groupId={currentGroup.id}
                        busy={busy}
                        onAdd={addMember}
                      />
                      {window.splitproConfig.canInviteNewMembers && (
                        <button
                          className="secondary-button new-member-button"
                          type="button"
                          onClick={() => {
                            setError('');
                            setMemberInviteOpen(true);
                          }}
                        >
                          {t('Per E-Mail einladen')}
                        </button>
                      )}
                      {window.splitproConfig.canInviteNewMembers && memberInviteOpen && (
                        <div className="modal-backdrop" role="presentation">
                          <form
                            className="app-modal new-member-modal"
                            role="dialog"
                            aria-modal="true"
                            aria-labelledby="invite-title"
                            onSubmit={(event) => {
                              event.preventDefault();
                              void addMember().then((added) => {
                                if (added) {
                                  setMemberInviteOpen(false);
                                }
                              });
                            }}
                          >
                            <div className="modal-heading">
                              <h2 id="invite-title">{t('Neues Mitglied einladen')}</h2>
                              <button
                                className="icon-button modal-close"
                                type="button"
                                aria-label={t('Dialog schließen')}
                                onClick={() => {
                                  setMemberInviteOpen(false);
                                  setError('');
                                }}
                                disabled={busy}
                              >
                                <CloseIcon />
                              </button>
                            </div>
                            <label htmlFor="invite-name">
                              {t('Anzeigename für neue Personen')}
                            </label>
                            <input
                              id="invite-name"
                              autoFocus
                              value={inviteName}
                              maxLength={100}
                              onChange={(event) => setInviteName(event.target.value)}
                            />

                            <label htmlFor="member-email">
                              {t('WordPress-Mitglied per E-Mail hinzufügen')}
                            </label>
                            <div className="invite-row">
                              <input
                                id="member-email"
                                type="email"
                                value={memberEmail}
                                onChange={(event) => setMemberEmail(event.target.value)}
                                placeholder="name@example.com"
                                required
                              />
                              <button className="secondary-button" disabled={busy}>
                                {t('Hinzufügen')}
                              </button>
                            </div>
                            <label className="account-create-toggle">
                              <input
                                type="checkbox"
                                checked={createWordPressAccount}
                                onChange={(event) =>
                                  setCreateWordPressAccount(event.target.checked)
                                }
                              />
                              {t('Subscriber-Konto erstellen, falls noch keines existiert')}
                            </label>
                            <p className="form-hint">
                              {t(
                                'Es wird kein Passwortlink versendet. Du kannst ihn im WordPress-Admin auslösen.',
                              )}
                            </p>
                            {error && (
                              <p className="notice error-notice" role="alert">
                                {error}
                              </p>
                            )}
                          </form>
                        </div>
                      )}
                    </>
                  )}
                </section>
              )}
              {showGroupSettingsMenu && currentGroup.can_manage && (
                <section
                  className="panel group-settings-panel"
                  aria-label={t('Gruppeneinstellungen')}
                >
                  <div className="group-setting-row group-currency-row">
                    <h2>
                      {t('Eingabewährung')}{' '}
                      <strong>{currentGroup.default_currency || 'EUR'}</strong>
                    </h2>
                    {!showCurrencyForm && (
                      <button
                        className="secondary-button"
                        type="button"
                        onClick={() => {
                          setGroupCurrencyDraft(currentGroup.default_currency || 'EUR');
                          setShowCurrencyForm(true);
                        }}
                      >
                        {t('Ändern')}
                      </button>
                    )}
                  </div>
                  {showCurrencyForm && (
                    <form
                      className="group-currency-form"
                      onSubmit={(event) => void saveGroupCurrency(event)}
                    >
                      <label htmlFor="group-currency">{t('Gruppenwährung (ISO-Code)')}</label>
                      <div className="invite-row">
                        <input
                          id="group-currency"
                          value={groupCurrencyDraft}
                          onChange={(event) =>
                            setGroupCurrencyDraft(event.target.value.toUpperCase())
                          }
                          pattern="[A-Z]{3}"
                          maxLength={3}
                          autoCapitalize="characters"
                          required
                        />
                        <button className="primary-button" disabled={busy}>
                          {t('Speichern')}
                        </button>
                        <button
                          className="secondary-button"
                          type="button"
                          onClick={() => setShowCurrencyForm(false)}
                          disabled={busy}
                        >
                          {t('Abbrechen')}
                        </button>
                      </div>
                    </form>
                  )}
                  {!currentGroup.archived_at && (
                    <form
                      className="group-setting-row group-avatar-setting"
                      onSubmit={(event) => void saveGroupAvatar(event)}
                    >
                      <div>
                        <label htmlFor="group-avatar-text">{t('Gruppenkürzel')}</label>
                        <p className="form-hint">
                          {t('Bis zu drei Buchstaben. Leer lassen für das automatische Kürzel.')}
                        </p>
                      </div>
                      <div className="invite-row">
                        <input
                          id="group-avatar-text"
                          value={groupAvatarDraft ?? currentGroup.avatar_text ?? ''}
                          placeholder={automaticGroupAvatar(currentGroup.name)}
                          onChange={(event) => setGroupAvatarDraft(event.target.value)}
                          autoCapitalize="characters"
                          spellCheck={false}
                        />
                        <button
                          className="secondary-button"
                          disabled={busy || groupAvatarDraft === null}
                        >
                          {t('Kürzel speichern')}
                        </button>
                      </div>
                    </form>
                  )}
                  {!currentGroup.archived_at && (
                    <div className="group-setting-row group-conversion-row">
                      <div>
                        <h2>{t('Saldo in Euro')}</h2>
                        <p className="form-hint">
                          {exchangeRatesQuery.data
                            ? t(
                                'Bestehende Fremdwährungsbuchungen zum EZB-Kurs vom {0} umrechnen.',
                                exchangeRatesQuery.data.date,
                              )
                            : exchangeRatesQuery.isError
                              ? t('Der EZB-Kurs ist gerade nicht verfügbar.')
                              : t('EZB-Kurs wird geladen …')}
                        </p>
                      </div>
                      <button
                        type="button"
                        className="secondary-button"
                        disabled={busy || !exchangeRatesQuery.data}
                        onClick={() => void convertGroupExpenses()}
                      >
                        {t('Alle in Euro umrechnen')}
                      </button>
                    </div>
                  )}
                  {(currentGroup.archived_at ||
                    (balancesQuery.isSuccess && simplifiedBalances.length === 0)) && (
                    <div className="group-setting-row group-archive-setting">
                      <div>
                        <h2>{currentGroup.archived_at ? t('Archiviert') : t('Gruppe')}</h2>
                        <strong>
                          {currentGroup.archived_at
                            ? t('Archivierte Gruppe')
                            : t('Gruppe archivieren')}
                        </strong>
                      </div>
                      <button
                        className="secondary-button"
                        onClick={() => void toggleGroupArchive()}
                        disabled={busy}
                      >
                        {currentGroup.archived_at ? t('Wiederherstellen') : t('Archivieren')}
                      </button>
                    </div>
                  )}
                </section>
              )}
              {!showGroupSettingsMenu && currentGroup.archived_at && (
                <div className="notice muted-notice">
                  {t('Diese Gruppe ist archiviert und kann nur angesehen werden.')}
                </div>
              )}
              {!showGroupSettingsMenu && (
                <button
                  className="own-balance-card"
                  type="button"
                  aria-haspopup="dialog"
                  onClick={() => setGroupBalanceDialogOpen(true)}
                >
                  <span className="own-balance-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" focusable="false">
                      <path d="M12 3v18M5 7h14M7 7l-4 8h8L7 7Zm10 0-4 8h8l-4-8ZM8 21h8" />
                    </svg>
                  </span>
                  <span className="own-balance-copy">
                    <span className="card-label">{t('MEINE BILANZ')}</span>
                    {ownBalanceValue}
                  </span>
                  <span className="own-balance-link">{t('Bilanz ansehen')}</span>
                </button>
              )}
              {showExpenseForm && (
                <div
                  className="modal-backdrop expense-modal-backdrop"
                  role="presentation"
                  onMouseDown={(event) => {
                    if (event.target === event.currentTarget) {
                      setShowExpenseForm(false);
                    }
                  }}
                >
                  <form
                    className="expense-form app-modal create-expense-modal"
                    onSubmit={createExpense}
                    onInvalidCapture={() =>
                      setError(t('Bitte prüfe die markierten Pflichtfelder.'))
                    }
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="create-expense-title"
                  >
                    <div className="form-title">
                      <div>
                        <span className="eyebrow">{currentGroup.name}</span>
                        <h2 id="create-expense-title">{t('Ausgabe erfassen')}</h2>
                      </div>
                      <button
                        className="icon-button modal-close"
                        type="button"
                        aria-label={t('Dialog schließen')}
                        onClick={() => setShowExpenseForm(false)}
                      >
                        <CloseIcon />
                      </button>
                    </div>
                    <label htmlFor="expense-name">{t('Beschreibung')}</label>
                    <input
                      id="expense-name"
                      autoFocus
                      value={expenseName}
                      onChange={(event) => setExpenseName(event.target.value)}
                      placeholder={t('z. B. Abendessen')}
                      maxLength={191}
                      required
                    />
                    <div className="form-row">
                      <div>
                        <label htmlFor="expense-amount">{t('Betrag')}</label>
                        <input
                          id="expense-amount"
                          inputMode="decimal"
                          value={expenseAmount}
                          onChange={(event) => {
                            const nextAmount = event.target.value;
                            if (!isDecimalInput(nextAmount)) {
                              return;
                            }
                            setExpenseAmount(nextAmount);
                            const payerIds = Object.keys(payerAmounts);
                            if (payerIds.length === 1 && payerIds[0]) {
                              setPayerAmounts({ [payerIds[0]]: nextAmount });
                            } else if (payerIds.length > 1 && !payerAmountsCustomized) {
                              const total = parseAmount(nextAmount);
                              if (total !== null && total > 0n) {
                                setPayerAmounts(splitPayerAmountEvenly(nextAmount, payerIds));
                              }
                            }
                            setError('');
                          }}
                          placeholder="0,00"
                          required
                        />
                      </div>
                      <div>
                        <label htmlFor="expense-currency">{t('Währung')}</label>
                        <input
                          id="expense-currency"
                          value={expenseCurrency}
                          onChange={(event) => setExpenseCurrency(event.target.value.toUpperCase())}
                          pattern="[A-Z]{3}"
                          maxLength={3}
                          required
                        />
                      </div>
                    </div>
                    <div className="expense-date-row">
                      <label htmlFor="expense-date">{t('Datum')}</label>
                      <input
                        className="date-input"
                        id="expense-date"
                        type="date"
                        value={expenseDate}
                        onChange={(event) => setExpenseDate(event.target.value)}
                        required
                      />
                      <RecurrenceButton active={recurring} onClick={toggleRecurrence} />
                    </div>
                    {recurring && (
                      <div className="form-row recurrence-fields">
                        <div>
                          <label htmlFor="repeat-interval">{t('Wiederholung')}</label>
                          <select
                            id="repeat-interval"
                            value={repeatInterval}
                            onChange={(event) => changeRepeatInterval(event.target.value)}
                          >
                            <option value="WEEKLY">{t('Wöchentlich')}</option>
                            <option value="MONTHLY">{t('Monatlich')}</option>
                            <option value="YEARLY">{t('Jährlich')}</option>
                          </select>
                        </div>
                        <div>
                          <label htmlFor="next-repeat">{t('Nächste Zahlung')}</label>
                          <input
                            className="date-input"
                            id="next-repeat"
                            type="date"
                            value={nextRepeat}
                            onChange={(event) => setNextRepeat(event.target.value)}
                            required
                          />
                        </div>
                      </div>
                    )}

                    <button
                      className={
                        errorSection === 'payers'
                          ? 'payer-summary-toggle field-invalid'
                          : 'payer-summary-toggle'
                      }
                      type="button"
                      aria-label={t('Bezahler ändern')}
                      aria-expanded={payerEditorOpen}
                      onClick={() => setPayerEditorOpen((open) => !open)}
                    >
                      <span>{t('Bezahlt von')}</span>
                      <strong>{payerSummary}</strong>
                      <span className="visually-hidden">
                        {payerEditorOpen ? t('Fertig') : t('Ändern')}
                      </span>
                      <span className="inline-edit-symbol" aria-hidden="true">
                        {payerEditorOpen ? '✓' : '✎'}
                      </span>
                    </button>
                    {payerEditorOpen && (
                      <fieldset className="payer-editor">
                        <legend>{t('Bezahlt von')}</legend>
                        {members.map((member) => {
                          const memberId = String(member.id);
                          const selected = Object.hasOwn(payerAmounts, memberId);
                          return (
                            <div className="payer-row" key={member.id}>
                              <label>
                                <input
                                  type="checkbox"
                                  aria-label={t('{0} als Zahler auswählen', member.display_name)}
                                  checked={selected}
                                  onChange={(event) => togglePayer(memberId, event.target.checked)}
                                />
                                <span>{member.display_name}</span>
                              </label>
                              {selected && (
                                <div className="split-value-input">
                                  <input
                                    aria-label={t('Von {0} bezahlt', member.display_name)}
                                    inputMode="decimal"
                                    value={payerAmounts[memberId] ?? ''}
                                    onChange={(event) => {
                                      if (!isDecimalInput(event.target.value)) {
                                        return;
                                      }
                                      setPayerAmountsCustomized(true);
                                      setPayerAmounts((current) => ({
                                        ...current,
                                        [memberId]: event.target.value,
                                      }));
                                      setError('');
                                    }}
                                    placeholder="0,00"
                                  />
                                  <span>{expenseCurrency}</span>
                                </div>
                              )}
                            </div>
                          );
                        })}
                      </fieldset>
                    )}
                    <div
                      className={
                        errorSection === 'split' ? 'split-editor field-invalid' : 'split-editor'
                      }
                    >
                      <div className="split-editor-summary">
                        <div>
                          <span className="eyebrow">{t('AUFTEILUNG')}</span>
                          <strong>
                            {expenseSplitType === 'EQUAL'
                              ? equalSplitSummary
                              : expenseSplitType === 'PERCENTAGE'
                                ? t('Prozent')
                                : expenseSplitType === 'SHARE'
                                  ? t('Anteile')
                                  : t('Beträge')}
                          </strong>
                        </div>
                        <button
                          className="icon-button inline-edit-button"
                          aria-label={
                            showExpenseSplitSettings
                              ? t('Aufteilung fertig')
                              : t('Aufteilung ändern')
                          }
                          title={showExpenseSplitSettings ? t('Fertig') : t('Aufteilung ändern')}
                          type="button"
                          aria-expanded={showExpenseSplitSettings}
                          onClick={() => setShowExpenseSplitSettings((open) => !open)}
                        >
                          {showExpenseSplitSettings ? '✓' : '✎'}
                        </button>
                      </div>
                      {showExpenseSplitSettings && (
                        <div className="split-editor-panel">
                          <fieldset>
                            <legend>{t('Aufteilung wählen')}</legend>
                            {(
                              [
                                ['EQUAL', t('Gleichmäßig'), '✓'],
                                ['PERCENTAGE', t('Prozent'), '%'],
                                ['SHARE', t('Anteile'), shareSplitIcon],
                                ['EXACT', t('Beträge'), '€'],
                              ] as const
                            ).map(([type, label, symbol]) => (
                              <label
                                className="split-mode-option"
                                key={type}
                                aria-label={label}
                                title={label}
                              >
                                <input
                                  type="radio"
                                  aria-label={label}
                                  name="expense-split-type"
                                  value={type}
                                  checked={expenseSplitType === type}
                                  onChange={() => changeExpenseSplitType(type)}
                                />
                                <span aria-hidden="true">{symbol}</span>
                              </label>
                            ))}
                          </fieldset>
                          {splitSelectionToggle}
                          <ul className="split-member-list">
                            {members.map((member) => (
                              <li key={member.id}>
                                <strong>{member.display_name}</strong>
                                {expenseSplitType === 'EQUAL' ? (
                                  <label className="split-check-option">
                                    <input
                                      type="checkbox"
                                      aria-label={t('{0} teilen', member.display_name)}
                                      checked={
                                        (expenseSplitValues[String(member.id)] ?? '1') !== '0'
                                      }
                                      onChange={(event) =>
                                        setExpenseSplitValues((values) => ({
                                          ...values,
                                          [String(member.id)]: event.target.checked ? '1' : '0',
                                        }))
                                      }
                                    />
                                  </label>
                                ) : (
                                  <div className="split-value-input">
                                    <input
                                      aria-label={
                                        expenseSplitType === 'EXACT'
                                          ? t('Betrag für {0}', member.display_name)
                                          : `${member.display_name}: ${expenseSplitType === 'PERCENTAGE' ? t('Prozent') : t('Anteile')}`
                                      }
                                      inputMode={
                                        expenseSplitType === 'EXACT' ||
                                        expenseSplitType === 'PERCENTAGE'
                                          ? 'decimal'
                                          : 'numeric'
                                      }
                                      value={expenseSplitValues[String(member.id)] ?? ''}
                                      onChange={(event) => {
                                        const value = event.target.value;
                                        const valid =
                                          expenseSplitType === 'SHARE'
                                            ? /^\d*$/.test(value)
                                            : isDecimalInput(value);
                                        if (valid) {
                                          setExpenseSplitValues((values) => ({
                                            ...values,
                                            [String(member.id)]: value,
                                          }));
                                        }
                                      }}
                                      placeholder={expenseSplitType === 'EXACT' ? '0,00' : '0'}
                                    />
                                    {expenseSplitType === 'PERCENTAGE' ? (
                                      <span>%</span>
                                    ) : expenseSplitType === 'EXACT' ? (
                                      <span>{expenseCurrency}</span>
                                    ) : null}
                                  </div>
                                )}
                              </li>
                            ))}
                          </ul>
                          {expenseSplitType === 'EXACT' && exactSplitRemaining !== null && (
                            <p className="split-progress" aria-live="polite">
                              {exactSplitRemaining > 0n
                                ? t(
                                    'Noch zu verteilen: {0}',
                                    money(exactSplitRemaining, expenseCurrency),
                                  )
                                : exactSplitRemaining < 0n
                                  ? t(
                                      'Zu viel verteilt: {0}',
                                      money(-exactSplitRemaining, expenseCurrency),
                                    )
                                  : t('Betrag vollständig verteilt')}
                            </p>
                          )}
                          {expenseSplitType === 'PERCENTAGE' && (
                            <p className="split-progress" aria-live="polite">
                              {percentageSplitRemaining > 0n
                                ? t('Noch zu verteilen: {0}', money(percentageSplitRemaining, '%'))
                                : percentageSplitRemaining < 0n
                                  ? t(
                                      'Zu viel verteilt: {0}',
                                      money(-percentageSplitRemaining, '%'),
                                    )
                                  : t('100 % verteilt')}
                            </p>
                          )}
                        </div>
                      )}
                    </div>
                    {conversionNeeded && (
                      <p className="fx-hint" role="status">
                        {convertedPreview !== null && conversionTarget && exchangeRatesQuery.data
                          ? t(
                              '{0} · EZB-Tageskurs vom {1}',
                              money(convertedPreview, conversionTarget),
                              exchangeRatesQuery.data.date,
                            )
                          : exchangeRatesQuery.isError
                            ? t(
                                'EZB-Kurs ist gerade nicht verfügbar. Die Zahlung kann erst nach erfolgreichem Abruf gespeichert werden.',
                              )
                            : exchangeRatesQuery.data
                              ? t('Für diese Währung veröffentlicht die EZB aktuell keinen Kurs.')
                              : t(
                                  'Wird zum aktuellen EZB-Tageskurs in die Gruppenwährung umgerechnet.',
                                )}
                      </p>
                    )}
                    <label
                      className="receipt-upload-label receipt-icon-button"
                      htmlFor="expense-receipt"
                      aria-label={t('Beleg anhängen')}
                      title={receiptFile?.name ?? t('Beleg anhängen')}
                    >
                      <svg viewBox="0 0 24 24" aria-hidden="true">
                        <path d="m8 12.5 6.7-6.7a3 3 0 0 1 4.2 4.2l-8.5 8.5a5 5 0 0 1-7.1-7.1l8.5-8.5" />
                      </svg>
                      <input
                        id="expense-receipt"
                        type="file"
                        accept="application/pdf,image/jpeg,image/png,image/webp"
                        onChange={(event) => setReceiptFile(event.target.files?.[0] ?? null)}
                      />
                    </label>
                    {error && (
                      <div
                        className="notice error-notice expense-form-error notice-dismissible"
                        role="alert"
                      >
                        <span>{error}</span>
                        <button
                          type="button"
                          onClick={() => setError('')}
                          aria-label={t('Fehlermeldung schließen')}
                        >
                          <CloseIcon />
                        </button>
                      </div>
                    )}
                    <button
                      className="primary-button"
                      disabled={busy || currentGroup.archived_at !== null}
                    >
                      {busy ? t('Speichert …') : t('Ausgabe speichern')}
                    </button>
                  </form>
                </div>
              )}
              {!showGroupSettingsMenu && (
                <div className="two-column">
                  <section className="panel" data-expanded={activityExpanded}>
                    <PanelToggle
                      label={t('Aktivität')}
                      controls="compact-activity"
                      expanded={activityExpanded}
                      onClick={() => setActivityExpanded((expanded) => !expanded)}
                    />
                    <div className="compact-panel-body" id="compact-activity">
                      <div className="panel-heading expense-panel-heading">
                        <div>
                          <h2 className="eyebrow">{t('Aktivität')}</h2>
                        </div>
                        <div className="expense-panel-actions">
                          <button
                            className="secondary-button compact-button"
                            type="button"
                            aria-expanded={groupAuditOpen}
                            onClick={() => setGroupAuditOpen((open) => !open)}
                          >
                            {groupAuditOpen ? t('Buchungen') : t('Änderungen')}
                          </button>
                          {!groupAuditOpen && (
                            <>
                              {!expensesQuery.isLoading && expenses.length > 0 && (
                                <button
                                  className="secondary-button compact-button"
                                  type="button"
                                  aria-pressed={expenseFilter === 'mine'}
                                  onClick={() =>
                                    setExpenseFilter(expenseFilter === 'mine' ? 'all' : 'mine')
                                  }
                                >
                                  {expenseFilter === 'mine' ? t('Alle') : t('Meine')}
                                </button>
                              )}
                              <button
                                className="icon-button expense-search-toggle"
                                type="button"
                                ref={expenseSearchToggle}
                                aria-label={t('Zahlungen suchen')}
                                title={
                                  expenseSearchOpen ? t('Suche schließen') : t('Zahlungen suchen')
                                }
                                aria-expanded={expenseSearchOpen}
                                aria-controls="expense-search-panel"
                                onClick={() =>
                                  expenseSearchOpen
                                    ? closeExpenseSearch()
                                    : setExpenseSearchOpen(true)
                                }
                              >
                                <svg viewBox="0 0 24 24" aria-hidden="true">
                                  <circle cx="10.5" cy="10.5" r="5.5" />
                                  <path d="m15 15 4 4" />
                                </svg>
                              </button>
                            </>
                          )}
                        </div>
                      </div>
                      {groupAuditOpen ? (
                        <section
                          className="group-audit-panel"
                          aria-label={t('Änderungsprotokoll der Gruppe')}
                        >
                          <h3>{t('Änderungen der Gruppe')}</h3>
                          <AuditLogList
                            events={groupAuditQuery.data ?? []}
                            loading={groupAuditQuery.isLoading}
                            error={groupAuditQuery.isError}
                            memberNames={memberNames}
                            onOpenExpense={(auditGroupId, expenseId) =>
                              void openPaymentInGroup(auditGroupId, expenseId)
                            }
                          />
                        </section>
                      ) : (
                        <>
                          <div id="expense-search-panel" hidden={!expenseSearchOpen}>
                            {expenseSearchOpen && (
                              <input
                                className="expense-search"
                                type="search"
                                aria-label={t('Zahlungen suchen')}
                                placeholder={t('Zahlung suchen')}
                                autoFocus
                                value={expenseSearch}
                                onChange={(event) => setExpenseSearch(event.target.value)}
                                onKeyDown={(event) => {
                                  if (event.key === 'Escape') {
                                    event.preventDefault();
                                    event.stopPropagation();
                                    closeExpenseSearch();
                                    expenseSearchToggle.current?.focus();
                                  }
                                }}
                              />
                            )}
                          </div>
                          {expensesQuery.isLoading ||
                          (normalizedExpenseSearch.length > 0 && expenseSearchQuery.isLoading) ? (
                            <div
                              className="panel-loading"
                              role="status"
                              aria-label={t('Zahlungen werden geladen')}
                            >
                              <span />
                              <span />
                              <span />
                            </div>
                          ) : expensesQuery.isError ||
                            (normalizedExpenseSearch.length > 0 && expenseSearchQuery.isError) ? (
                            <p className="empty-state" role="alert">
                              {expenseLoadError instanceof Error
                                ? expenseLoadError.message
                                : t('Zahlungen konnten nicht geladen werden.')}
                            </p>
                          ) : expenses.length === 0 && normalizedExpenseSearch.length === 0 ? (
                            <p className="empty-state">
                              {t('Noch keine Zahlungen in dieser Gruppe.')}
                            </p>
                          ) : visibleExpenses.length === 0 ? (
                            <p className="empty-state">
                              {normalizedExpenseSearch
                                ? t('Keine passenden Zahlungen.')
                                : t('Keine Zahlungen mit dir.')}
                            </p>
                          ) : (
                            <>
                              <ul className="expense-list">
                                {expenseMonthGroups.map(([monthKey, month]) => (
                                  <li className="expense-month-group" key={monthKey}>
                                    <h3>{month.label}</h3>
                                    <ul>
                                      {month.expenses.map((expense, index) => {
                                        const day = expense.expense_date.slice(0, 10);
                                        const startsDay =
                                          index === 0 ||
                                          month.expenses[index - 1]?.expense_date.slice(0, 10) !==
                                            day;
                                        const personal = expensePersonalSummary(
                                          expense,
                                          window.splitproConfig.currentUserId,
                                          memberNames,
                                        );
                                        const paymentType = expense.repeat_interval
                                          ? 'recurring'
                                          : expense.split_type === 'SETTLEMENT'
                                            ? 'payment'
                                            : 'expense';
                                        const expenseLabel = displayExpenseName(expense);
                                        const dateParts = expenseDateParts(expense.expense_date);
                                        const frequency = expense.repeat_interval
                                          ? recurrenceLabel(expense.repeat_interval).replace(
                                              /^./,
                                              (letter) => letter.toLocaleUpperCase(locale),
                                            )
                                          : null;
                                        return (
                                          <li key={expense.id}>
                                            {startsDay && (
                                              <h4 className="mobile-expense-day">
                                                {expenseDayHeading(day, index === 0)}
                                              </h4>
                                            )}
                                            <button
                                              className="expense-row-trigger"
                                              type="button"
                                              aria-label={t(
                                                '{0}, {1}. {2}{3}Details öffnen.',
                                                expenseLabel,
                                                expenseDateLabel(expense.expense_date),
                                                frequency
                                                  ? `${t('Wiederholung: {0}.', frequency)} `
                                                  : '',
                                                expense.split_type === 'SETTLEMENT'
                                                  ? `${personal.payerLabel}. `
                                                  : '',
                                              )}
                                              aria-description={`${personal.payerLabel}. ${money(expense.amount, expense.currency)}${personal.relationLabel ? `. ${personal.relationLabel}: ${money(personal.relationAmount, expense.currency)}` : ''}`}
                                              onClick={() => setViewingExpenseId(expense.id)}
                                            >
                                              <span className="expense-date-badge">
                                                <span>{dateParts.day}</span>
                                                {dateParts.month && (
                                                  <small>{dateParts.month}</small>
                                                )}
                                              </span>
                                              <span className="expense-title">
                                                {paymentType !== 'expense' && (
                                                  <span
                                                    className={`expense-type-icon expense-type-icon-${paymentType}`}
                                                    aria-hidden="true"
                                                  >
                                                    {paymentType === 'payment' ? (
                                                      <svg viewBox="0 0 24 24" focusable="false">
                                                        <path d="M4 12h15m0 0-5-5m5 5-5 5" />
                                                      </svg>
                                                    ) : (
                                                      <svg viewBox="0 0 24 24" focusable="false">
                                                        <path d="M20 7v5h-5M4 17v-5h5" />
                                                        <path d="M5.6 9a7 7 0 0 1 11.6-2L20 12M4 12l2.8 5a7 7 0 0 0 11.6-2" />
                                                      </svg>
                                                    )}
                                                  </span>
                                                )}
                                                <span className="expense-title-copy">
                                                  <strong className="expense-name-text">
                                                    {expenseLabel}
                                                    {expense.has_receipt && <ReceiptIndicator />}
                                                  </strong>
                                                  <small className="mobile-expense-payer">
                                                    {personal.compactPayerLabel}
                                                  </small>
                                                  {frequency && (
                                                    <span className="recurrence-label">
                                                      {frequency}
                                                    </span>
                                                  )}
                                                </span>
                                              </span>
                                              <span className="expense-personal">
                                                <span className="expense-personal-item">
                                                  <small>{personal.payerLabel}</small>
                                                  <strong>
                                                    {money(
                                                      expense.original_amount ?? expense.amount,
                                                      expense.original_currency ?? expense.currency,
                                                    )}
                                                  </strong>
                                                </span>
                                                {personal.relationLabel && (
                                                  <span className="expense-personal-item">
                                                    <small>{personal.relationLabel}</small>
                                                    <strong className={personal.relationTone}>
                                                      <span className="mobile-expense-sign">
                                                        {personal.relationTone === 'balance-credit'
                                                          ? '+'
                                                          : '−'}
                                                      </span>
                                                      {money(
                                                        personal.relationAmount,
                                                        expense.currency,
                                                      )}
                                                    </strong>
                                                  </span>
                                                )}
                                              </span>
                                              {expense.original_amount &&
                                                expense.original_currency && (
                                                  <small className="fx-expense-note">
                                                    {money(expense.amount, expense.currency)}{' '}
                                                    {t('umgerechnet')}
                                                  </small>
                                                )}
                                            </button>
                                          </li>
                                        );
                                      })}
                                    </ul>
                                  </li>
                                ))}
                              </ul>
                              <p className="mobile-expense-legend">
                                {t('Betrag mit Vorzeichen: dein Saldo aus dem Eintrag.')}
                              </p>
                            </>
                          )}
                          {(normalizedExpenseSearch
                            ? expenseSearchQuery.hasNextPage
                            : canLoadOlderExpenses) && (
                            <button
                              className="secondary-button load-older-expenses"
                              type="button"
                              disabled={
                                loadingOlderExpenses || expenseSearchQuery.isFetchingNextPage
                              }
                              onClick={() =>
                                normalizedExpenseSearch
                                  ? void expenseSearchQuery.fetchNextPage()
                                  : void loadOlderExpenses()
                              }
                            >
                              {loadingOlderExpenses || expenseSearchQuery.isFetchingNextPage
                                ? t('Lädt …')
                                : t('Ältere Zahlungen laden')}
                            </button>
                          )}
                        </>
                      )}
                    </div>
                  </section>
                  <section
                    className="panel"
                    id="group-balances"
                    aria-label={t('Gruppenbilanz')}
                    data-expanded={groupBalanceExpanded}
                  >
                    <PanelToggle
                      label={t('Gruppenbilanz')}
                      controls="compact-balances"
                      expanded={groupBalanceExpanded}
                      onClick={() => setGroupBalanceExpanded((expanded) => !expanded)}
                    />
                    <div className="compact-panel-body" id="compact-balances">
                      <div className="panel-heading">
                        <span className="eyebrow">{t('GRUPPENBILANZ')}</span>
                      </div>
                      {!groupBalanceDialogOpen && groupBalanceContent}
                    </div>
                  </section>
                </div>
              )}
            </>
          )}
        </section>
      </div>
      {exportMenuOpen && (
        <div
          className="modal-backdrop"
          role="presentation"
          onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
              setExportMenuOpen(false);
            }
          }}
        >
          <section
            className="app-modal export-format-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="export-format-title"
          >
            <div className="modal-heading">
              <h2 id="export-format-title">{t('Daten exportieren')}</h2>
              <button
                type="button"
                className="icon-button modal-close"
                aria-label={t('Export schließen')}
                onClick={() => setExportMenuOpen(false)}
              >
                <CloseIcon />
              </button>
            </div>
            <button
              type="button"
              className="primary-button"
              autoFocus
              onClick={() => void exportData('xlsx')}
            >
              Excel (.xlsx)
            </button>
            <button
              type="button"
              className="secondary-button"
              onClick={() => void exportData('json')}
            >
              JSON (.json)
            </button>
          </section>
        </div>
      )}
      {viewingExpense && (
        <div
          className="modal-backdrop"
          role="presentation"
          onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
              setViewingExpenseId(null);
            }
          }}
        >
          <section
            className="app-modal payment-detail-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="payment-detail-title"
          >
            <div className="modal-heading">
              <div>
                {viewingExpense.repeat_interval && (
                  <span className="eyebrow">{t('WIEDERKEHREND')}</span>
                )}
                <h2 id="payment-detail-title">{displayExpenseName(viewingExpense)}</h2>
              </div>
              <button
                className="icon-button modal-close"
                type="button"
                aria-label={t('Details schließen')}
                onClick={() => setViewingExpenseId(null)}
              >
                <CloseIcon />
              </button>
            </div>
            <p className="payment-detail-amount">
              {money(
                viewingExpense.original_amount ?? viewingExpense.amount,
                viewingExpense.original_currency ?? viewingExpense.currency,
              )}
            </p>
            {viewingExpense.original_amount && viewingExpense.original_currency && (
              <p className="form-hint">
                {money(viewingExpense.amount, viewingExpense.currency)} {t('umgerechnet')}
                {viewingExpense.exchange_rate_date
                  ? ` ${t('· EZB-Kurs vom {0}', viewingExpense.exchange_rate_date)}`
                  : ''}
              </p>
            )}
            <p className="payment-detail-date">{expenseDateLabel(viewingExpense.expense_date)}</p>
            <dl className="payment-detail-people">
              <div>
                <dt>{t('Bezahlt von')}</dt>
                <dd>
                  {(
                    viewingExpense.payers ?? [
                      { user_id: viewingExpense.paid_by, amount: viewingExpense.amount },
                    ]
                  )
                    .map(
                      (payer) =>
                        `${expenseParticipantName(payer, memberNames)} · ${money(payer.amount, viewingExpense.currency)}`,
                    )
                    .join(', ')}
                </dd>
              </div>
              <div>
                <dt>
                  {viewingExpense.split_type === 'SETTLEMENT' ? t('Empfänger') : t('Geteilt mit')}
                </dt>
                <dd>
                  {viewingExpense.participants
                    .filter((participant) => BigInt(participant.amount) < 0n)
                    .map((participant) => expenseParticipantName(participant, memberNames))
                    .join(', ') || t('Niemand')}
                </dd>
              </div>
            </dl>
            {mirrorPayment && mirrorGroup && (
              <button
                type="button"
                className="secondary-button"
                disabled={busy}
                onClick={() => void openPaymentInGroup(mirrorPayment.group_id, mirrorPayment.id)}
              >
                {t('Spiegelzahlung in')} {mirrorGroup.name} {t('öffnen')}
              </button>
            )}
            {currentGroup &&
              !currentGroup.is_fallback &&
              !currentGroup.archived_at &&
              viewingExpense.currency !== 'EUR' &&
              !mirrorPayment && (
                <button
                  type="button"
                  className="secondary-button"
                  disabled={busy || !exchangeRatesQuery.data}
                  onClick={() => void convertGroupExpenses(viewingExpense)}
                >
                  {t('In Euro umrechnen')}
                </button>
              )}
            {error && (
              <p className="notice error-notice" role="alert">
                {error}
              </p>
            )}
            <div className="payment-detail-actions">
              <button
                className="icon-button danger-button"
                type="button"
                aria-label={t('Zahlung löschen')}
                title={t('Zahlung löschen')}
                disabled={Boolean(currentGroup?.archived_at)}
                onClick={() => {
                  setDeleteComment('');
                  setDeleteExpenseId(viewingExpense.id);
                }}
              >
                <svg viewBox="0 0 24 24" aria-hidden="true">
                  <path d="M4 7h16M9 7V4h6v3m3 0-1 13H7L6 7m4 4v5m4-5v5" />
                </svg>
              </button>
              <button
                className="icon-button"
                type="button"
                aria-label={t('Zahlung bearbeiten')}
                title={t('Zahlung bearbeiten')}
                disabled={busy || Boolean(currentGroup?.archived_at)}
                onClick={() => void openExpenseEdit(viewingExpense)}
              >
                <svg viewBox="0 0 24 24" aria-hidden="true">
                  <path d="M12 20h9" />
                  <path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4Z" />
                </svg>
              </button>
            </div>
          </section>
        </div>
      )}
      {deleteExpenseId && deletingExpense && (
        <div
          className="modal-backdrop"
          role="presentation"
          onMouseDown={(event) => {
            if (event.target === event.currentTarget && !busy) {
              setDeleteExpenseId(null);
            }
          }}
        >
          <section
            className="app-modal delete-confirm-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="delete-confirm-title"
          >
            <div className="modal-heading">
              <div>
                <span className="eyebrow">{t('ZAHLUNG')}</span>
                <h2 id="delete-confirm-title">{t('Zahlung löschen')}</h2>
              </div>
              <button
                className="icon-button modal-close"
                type="button"
                aria-label={t('Löschen abbrechen')}
                disabled={busy}
                onClick={() => setDeleteExpenseId(null)}
              >
                <CloseIcon />
              </button>
            </div>
            <p>{displayExpenseName(deletingExpense)}</p>
            {deletingExpense.repeat_interval && (
              <p className="recurrence-history-note">
                {t('Beende zuerst die Wiederholung. Frühere Zahlungen bleiben erhalten.')}
              </p>
            )}
            <label htmlFor="expense-delete-comment">{t('Kommentar zum Löschen (Pflicht)')}</label>
            <textarea
              id="expense-delete-comment"
              value={deleteComment}
              onChange={(event) => setDeleteComment(event.target.value)}
              maxLength={4000}
              rows={3}
              required
            />
            {error && (
              <p className="error-text" role="alert">
                {error}
              </p>
            )}
            <div className="modal-actions">
              <button
                className="secondary-button"
                type="button"
                disabled={busy}
                onClick={() => setDeleteExpenseId(null)}
              >
                {t('Abbrechen')}
              </button>
              <button
                className="secondary-button danger-button"
                type="button"
                disabled={busy || Boolean(deletingExpense.repeat_interval) || !deleteComment.trim()}
                onClick={() => void deleteEditedExpense()}
              >
                {busy ? t('Löscht …') : t('Zahlung löschen')}
              </button>
            </div>
          </section>
        </div>
      )}
      {editingExpense && (
        <div
          className="modal-backdrop expense-modal-backdrop"
          role="presentation"
          onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
              closeExpenseEditor();
            }
          }}
        >
          <section
            className="app-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="expense-edit-title"
          >
            <div className="modal-heading">
              <div>
                <span className="eyebrow">{t('ZAHLUNG')}</span>
                <h2 id="expense-edit-title">
                  {seriesEditMode ? t('Serie bearbeiten') : t('Zahlung bearbeiten')}
                </h2>
              </div>
              <button
                className="icon-button modal-close"
                type="button"
                aria-label={t('Dialog schließen')}
                autoFocus
                onClick={closeExpenseEditor}
              >
                <CloseIcon />
              </button>
            </div>
            <p className="modal-expense-summary">
              <strong>{displayExpenseName(editingExpense)}</strong>
              <span>
                {money(editingExpense.amount, editingExpense.currency)} ·{' '}
                {expenseDateLabel(editingExpense.expense_date)}
              </span>
              {seriesEditMode && (
                <small className="recurrence-history-note">
                  {t(
                    'Änderungen gelten für künftige Ausführungen. Bereits erfasste Zahlungen bleiben unverändert.',
                  )}
                </small>
              )}
            </p>
            <form
              className="payment-edit-form"
              onSubmit={(event) => void saveEditedExpense(event)}
              onInvalidCapture={() => setError(t('Bitte prüfe die markierten Pflichtfelder.'))}
            >
              <span className="eyebrow">{t('ZAHLUNGSDATEN')}</span>
              <label htmlFor="edit-expense-name">{t('Beschreibung')}</label>
              <input
                id="edit-expense-name"
                value={expenseName}
                onChange={(event) => setExpenseName(event.target.value)}
                maxLength={191}
                required
              />
              <div className="form-row">
                <div>
                  <label htmlFor="edit-expense-amount">{t('Betrag')}</label>
                  <input
                    id="edit-expense-amount"
                    inputMode="decimal"
                    value={expenseAmount}
                    onChange={(event) => {
                      const nextAmount = event.target.value;
                      if (!isDecimalInput(nextAmount)) {
                        return;
                      }
                      setExpenseAmount(nextAmount);
                      const payerIds = Object.keys(payerAmounts);
                      if (payerIds.length === 1 && payerIds[0]) {
                        setPayerAmounts({ [payerIds[0]]: nextAmount });
                      } else if (payerIds.length > 1 && !payerAmountsCustomized) {
                        const total = parseAmount(nextAmount);
                        if (total !== null && total > 0n) {
                          setPayerAmounts(splitPayerAmountEvenly(nextAmount, payerIds));
                        }
                      }
                      setError('');
                    }}
                    required
                  />
                </div>
                <div>
                  <label htmlFor="edit-expense-currency">{t('Währung')}</label>
                  <input
                    id="edit-expense-currency"
                    value={expenseCurrency}
                    onChange={(event) => setExpenseCurrency(event.target.value.toUpperCase())}
                    pattern="[A-Z]{3}"
                    maxLength={3}
                    required
                  />
                </div>
              </div>
              <div className="expense-date-row">
                <label htmlFor="edit-expense-date">{t('Datum')}</label>
                <input
                  className="date-input"
                  id="edit-expense-date"
                  type="date"
                  value={expenseDate}
                  onChange={(event) => setExpenseDate(event.target.value)}
                  required
                />
                {canToggleEditedRecurrence && (
                  <RecurrenceButton active={recurring} onClick={toggleRecurrence} />
                )}
              </div>
              {canToggleEditedRecurrence && (
                <>
                  {' '}
                  {editingExpense.repeat_interval && !recurring && (
                    <p className="recurrence-history-note" role="status">
                      {t(
                        'Beim Speichern endet nur die Wiederholung. Alle bereits erfassten Zahlungen bleiben erhalten.',
                      )}
                    </p>
                  )}
                  {recurring && (
                    <div className="form-row recurrence-fields">
                      <div>
                        <label htmlFor="edit-repeat-interval">{t('Wiederholung')}</label>
                        <select
                          id="edit-repeat-interval"
                          value={repeatInterval}
                          onChange={(event) => changeRepeatInterval(event.target.value)}
                        >
                          <option value="DAILY">{t('Täglich')}</option>
                          <option value="WEEKLY">{t('Wöchentlich')}</option>
                          <option value="MONTHLY">{t('Monatlich')}</option>
                          <option value="YEARLY">{t('Jährlich')}</option>
                        </select>
                      </div>
                      <div>
                        <label htmlFor="edit-next-repeat">{t('Nächste Zahlung')}</label>
                        <input
                          className="date-input"
                          id="edit-next-repeat"
                          type="date"
                          value={nextRepeat}
                          onChange={(event) => setNextRepeat(event.target.value)}
                          required
                        />
                      </div>
                    </div>
                  )}
                </>
              )}
              <button
                className={
                  errorSection === 'payers'
                    ? 'payer-summary-toggle field-invalid'
                    : 'payer-summary-toggle'
                }
                type="button"
                aria-label={t('Bezahler ändern')}
                aria-expanded={payerEditorOpen}
                onClick={() => setPayerEditorOpen((open) => !open)}
              >
                <span>{t('Bezahlt von')}</span>
                <strong>{payerSummary}</strong>
                <span className="visually-hidden">
                  {payerEditorOpen ? t('Fertig') : t('Ändern')}
                </span>
                <span className="inline-edit-symbol" aria-hidden="true">
                  {payerEditorOpen ? '✓' : '✎'}
                </span>
              </button>
              {payerEditorOpen && (
                <fieldset className="payer-editor">
                  <legend>{t('Bezahlt von')}</legend>
                  {members.map((member) => {
                    const memberId = String(member.id);
                    const selected = Object.hasOwn(payerAmounts, memberId);
                    return (
                      <div className="payer-row" key={member.id}>
                        <label>
                          <input
                            type="checkbox"
                            aria-label={t('{0} als Zahler auswählen', member.display_name)}
                            checked={selected}
                            onChange={(event) => togglePayer(memberId, event.target.checked)}
                          />
                          <span>{member.display_name}</span>
                        </label>
                        {selected && (
                          <div className="split-value-input">
                            <input
                              aria-label={t('Von {0} bezahlt', member.display_name)}
                              inputMode="decimal"
                              value={payerAmounts[memberId] ?? ''}
                              onChange={(event) => {
                                if (!isDecimalInput(event.target.value)) {
                                  return;
                                }
                                setPayerAmountsCustomized(true);
                                setPayerAmounts((current) => ({
                                  ...current,
                                  [memberId]: event.target.value,
                                }));
                                setError('');
                              }}
                              placeholder="0,00"
                            />
                            <span>{expenseCurrency}</span>
                          </div>
                        )}
                      </div>
                    );
                  })}
                  <p className="form-hint">
                    {t(
                      'Die Beträge der ausgewählten Zahlenden müssen zusammen dem Gesamtbetrag entsprechen.',
                    )}
                  </p>
                </fieldset>
              )}
              {editingExpense.split_type === 'SETTLEMENT' ? (
                <>
                  <label htmlFor="edit-settlement-recipient">{t('Ausgleich an')}</label>
                  <select
                    id="edit-settlement-recipient"
                    value={editSettlementTo}
                    onChange={(event) => setEditSettlementTo(event.target.value)}
                    required
                  >
                    {members
                      .filter((member) => String(member.id) !== selectedPayerId)
                      .map((member) => (
                        <option key={member.id} value={member.id}>
                          {member.display_name}
                        </option>
                      ))}
                  </select>
                </>
              ) : (
                <div
                  className={
                    errorSection === 'split' ? 'split-editor field-invalid' : 'split-editor'
                  }
                >
                  <div className="split-editor-summary">
                    <div>
                      <span className="eyebrow">{t('AUFTEILUNG')}</span>
                      <strong>
                        {expenseSplitType === 'EQUAL'
                          ? equalSplitSummary
                          : expenseSplitType === 'PERCENTAGE'
                            ? t('Prozent')
                            : expenseSplitType === 'SHARE'
                              ? t('Anteile')
                              : t('Beträge')}
                      </strong>
                    </div>
                    <button
                      className="icon-button inline-edit-button"
                      aria-label={
                        showExpenseSplitSettings ? t('Aufteilung fertig') : t('Aufteilung ändern')
                      }
                      title={showExpenseSplitSettings ? t('Fertig') : t('Aufteilung ändern')}
                      type="button"
                      aria-expanded={showExpenseSplitSettings}
                      onClick={() => setShowExpenseSplitSettings((open) => !open)}
                    >
                      {showExpenseSplitSettings ? '✓' : '✎'}
                    </button>
                  </div>
                  {showExpenseSplitSettings && (
                    <div className="split-editor-panel">
                      <fieldset>
                        <legend>{t('Aufteilung wählen')}</legend>
                        {(
                          [
                            ['EQUAL', t('Gleichmäßig'), '✓'],
                            ['PERCENTAGE', t('Prozent'), '%'],
                            ['SHARE', t('Anteile'), shareSplitIcon],
                            ['EXACT', t('Beträge'), '€'],
                          ] as const
                        ).map(([type, label, symbol]) => (
                          <label
                            className="split-mode-option"
                            key={type}
                            aria-label={label}
                            title={label}
                          >
                            <input
                              type="radio"
                              aria-label={label}
                              name="edit-expense-split-type"
                              checked={expenseSplitType === type}
                              onChange={() => changeExpenseSplitType(type)}
                            />
                            <span aria-hidden="true">{symbol}</span>
                          </label>
                        ))}
                      </fieldset>
                      {splitSelectionToggle}
                      <ul className="split-member-list">
                        {members.map((member) => (
                          <li key={member.id}>
                            <strong>{member.display_name}</strong>
                            {expenseSplitType === 'EQUAL' ? (
                              <label className="split-check-option">
                                <input
                                  type="checkbox"
                                  aria-label={t('{0} teilen', member.display_name)}
                                  checked={(expenseSplitValues[String(member.id)] ?? '1') !== '0'}
                                  onChange={(event) =>
                                    setExpenseSplitValues((values) => ({
                                      ...values,
                                      [String(member.id)]: event.target.checked ? '1' : '0',
                                    }))
                                  }
                                />
                              </label>
                            ) : (
                              <div className="split-value-input">
                                <input
                                  aria-label={
                                    expenseSplitType === 'EXACT'
                                      ? t('Betrag für {0}', member.display_name)
                                      : `${member.display_name}: ${expenseSplitType === 'PERCENTAGE' ? t('Prozent') : t('Anteile')}`
                                  }
                                  inputMode={expenseSplitType === 'SHARE' ? 'numeric' : 'decimal'}
                                  value={expenseSplitValues[String(member.id)] ?? ''}
                                  onChange={(event) => {
                                    const value = event.target.value;
                                    const valid =
                                      expenseSplitType === 'SHARE'
                                        ? /^\d*$/.test(value)
                                        : isDecimalInput(value);
                                    if (valid) {
                                      setExpenseSplitValues((values) => ({
                                        ...values,
                                        [String(member.id)]: value,
                                      }));
                                    }
                                  }}
                                />
                                {expenseSplitType === 'PERCENTAGE' ? (
                                  <span>%</span>
                                ) : expenseSplitType === 'EXACT' ? (
                                  <span>{expenseCurrency}</span>
                                ) : null}
                              </div>
                            )}
                          </li>
                        ))}
                      </ul>
                      {expenseSplitType === 'EXACT' && exactSplitRemaining !== null && (
                        <p className="split-progress" aria-live="polite">
                          {exactSplitRemaining > 0n
                            ? t(
                                'Noch zu verteilen: {0}',
                                money(exactSplitRemaining, expenseCurrency),
                              )
                            : exactSplitRemaining < 0n
                              ? t(
                                  'Zu viel verteilt: {0}',
                                  money(-exactSplitRemaining, expenseCurrency),
                                )
                              : t('Betrag vollständig verteilt')}
                        </p>
                      )}
                      {expenseSplitType === 'PERCENTAGE' && (
                        <p className="split-progress" aria-live="polite">
                          {percentageSplitRemaining > 0n
                            ? t('Noch zu verteilen: {0}', money(percentageSplitRemaining, '%'))
                            : percentageSplitRemaining < 0n
                              ? t('Zu viel verteilt: {0}', money(-percentageSplitRemaining, '%'))
                              : t('100 % verteilt')}
                        </p>
                      )}
                    </div>
                  )}
                </div>
              )}
              {!canToggleEditedRecurrence && editingExpense.series_active ? (
                <div className="recurrence-series-action">
                  <p>
                    {editingExpense.recurring_id
                      ? t('Diese Zahlung gehört zu einer aktiven Wiederholung.')
                      : t('Für diese Zahlung ist eine Wiederholung aktiv.')}
                  </p>
                  <button
                    className="secondary-button"
                    type="button"
                    disabled={busy}
                    onClick={() => void openSeriesEdit(editingExpense)}
                  >
                    {t('Serie bearbeiten')}
                  </button>
                </div>
              ) : !canToggleEditedRecurrence && editingExpense.recurring_id ? (
                <p className="form-hint">
                  {t(
                    'Diese Zahlung gehört zu einer beendeten Serie. Sie kann einzeln bearbeitet werden.',
                  )}
                </p>
              ) : null}
              {error && (
                <div
                  className="notice error-notice expense-form-error notice-dismissible"
                  role="alert"
                >
                  <span>{error}</span>
                  <button
                    type="button"
                    onClick={() => setError('')}
                    aria-label={t('Fehlermeldung schließen')}
                  >
                    <CloseIcon />
                  </button>
                </div>
              )}
              {!currentGroup?.archived_at && (
                <button className="primary-button" disabled={busy}>
                  {busy
                    ? t('Speichert …')
                    : seriesEditMode
                      ? t('Serie speichern')
                      : t('Änderungen speichern')}
                </button>
              )}
            </form>
            <section className="modal-section" aria-labelledby="expense-attachments-title">
              <h3 id="expense-attachments-title">{t('Belege')}</h3>
              {attachmentsQuery.isLoading ? (
                <p className="form-hint" role="status">
                  {t('Belege werden geladen …')}
                </p>
              ) : attachments.length ? (
                <ul className="modal-attachment-list">
                  {attachments.map((attachment) => (
                    <li key={attachment.id}>
                      <a className="receipt-link" href={attachment.download_url}>
                        {attachment.original_name}
                      </a>
                    </li>
                  ))}
                </ul>
              ) : null}
              {attachmentsQuery.hasNextPage && (
                <button
                  className="secondary-button"
                  type="button"
                  disabled={attachmentsQuery.isFetchingNextPage}
                  onClick={() => void attachmentsQuery.fetchNextPage()}
                >
                  {t('Weitere Belege laden')}
                </button>
              )}
              {!currentGroup?.archived_at && (
                <label
                  className="receipt-upload-label modal-upload-label receipt-icon-button"
                  aria-label={t('Beleg anhängen')}
                  title={t('Beleg anhängen')}
                >
                  <svg viewBox="0 0 24 24" aria-hidden="true">
                    <path d="m8 12.5 6.7-6.7a3 3 0 0 1 4.2 4.2l-8.5 8.5a5 5 0 0 1-7.1-7.1l8.5-8.5" />
                  </svg>
                  <input
                    aria-label={t('Beleg für {0} anhängen', editingExpense.name)}
                    type="file"
                    accept="application/pdf,image/jpeg,image/png,image/webp"
                    disabled={busy}
                    onChange={(event) => {
                      const file = event.target.files?.[0];
                      if (file) {
                        void uploadReceipt(editingExpense.id, file);
                      }
                      event.target.value = '';
                    }}
                  />
                </label>
              )}
            </section>
            <section className="modal-section" aria-label={t('Kommentare')}>
              {comments.length > 0 && <h3>{t('Kommentare')}</h3>}
              {commentsQuery.isLoading ? (
                <p className="form-hint" role="status">
                  {t('Kommentare werden geladen …')}
                </p>
              ) : comments.length ? (
                <ul className="modal-comment-list">
                  {comments.map((comment) => (
                    <li className="expense-comment" key={comment.id}>
                      <strong>{comment.author_name}</strong> <CommentText text={comment.body} />
                    </li>
                  ))}
                </ul>
              ) : null}
              {commentsQuery.hasNextPage && (
                <button
                  className="secondary-button"
                  type="button"
                  disabled={commentsQuery.isFetchingNextPage}
                  onClick={() => void commentsQuery.fetchNextPage()}
                >
                  {t('Weitere Kommentare laden')}
                </button>
              )}
              {!currentGroup?.archived_at && (
                <form
                  className="comment-form modal-comment-form"
                  onSubmit={(event) => void addComment(event, editingExpense.id)}
                >
                  <textarea
                    id="expense-comment"
                    aria-label={t('Kommentar hinzufügen')}
                    value={commentDraft}
                    onChange={(event) => setCommentDraft(event.target.value)}
                    maxLength={4000}
                    rows={3}
                  />
                  <button
                    className="icon-button comment-submit-button"
                    type="submit"
                    aria-label={t('Kommentar speichern')}
                    title={t('Kommentar speichern')}
                    disabled={busy || !commentDraft.trim()}
                  >
                    <svg aria-hidden="true" viewBox="0 0 24 24">
                      <path d="M12 5v14M5 12h14" />
                    </svg>
                  </button>
                </form>
              )}
            </section>
            <div className="modal-section">
              <div className="modal-section-heading">
                <button
                  className="secondary-button compact-button"
                  type="button"
                  aria-expanded={paymentAuditOpen}
                  aria-controls="expense-audit-panel"
                  onClick={() => setPaymentAuditOpen((open) => !open)}
                >
                  {paymentAuditOpen ? t('Änderungen ausblenden') : t('Änderungen anzeigen')}
                </button>
              </div>
              <div id="expense-audit-panel" hidden={!paymentAuditOpen}>
                {paymentAuditOpen && (
                  <AuditLogList
                    events={paymentAuditQuery.data ?? []}
                    loading={paymentAuditQuery.isLoading}
                    error={paymentAuditQuery.isError}
                    memberNames={memberNames}
                  />
                )}
              </div>
            </div>
          </section>
        </div>
      )}
      {groupBalanceDialogOpen && !selectedGroupBalanceMember && (
        <div
          className="modal-backdrop"
          role="presentation"
          onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
              setGroupBalanceDialogOpen(false);
            }
          }}
        >
          <section
            className="app-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="group-balance-dialog-title"
          >
            <div className="modal-heading">
              <h2 id="group-balance-dialog-title">{t('Gruppenbilanz')}</h2>
              <button
                className="icon-button modal-close"
                type="button"
                aria-label={t('Dialog schließen')}
                autoFocus
                onClick={() => setGroupBalanceDialogOpen(false)}
              >
                <CloseIcon />
              </button>
            </div>
            {groupBalanceContent}
          </section>
        </div>
      )}
      {selectedGroupBalanceMember && (
        <div
          className="modal-backdrop"
          role="presentation"
          onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
              setGroupBalanceMemberId(null);
            }
          }}
        >
          <section
            className="app-modal balance-detail-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="group-member-balance-title"
          >
            <div className="modal-heading">
              <div>
                <span className="eyebrow">{t('GRUPPENBILANZ')}</span>
                <h2 id="group-member-balance-title">{selectedGroupBalanceMember.display_name}</h2>
              </div>
              <button
                className="icon-button modal-close"
                type="button"
                aria-label={t('Bilanzdetails schließen')}
                autoFocus
                onClick={() => setGroupBalanceMemberId(null)}
              >
                <CloseIcon />
              </button>
            </div>
            {selectedMemberTransfers.length === 0 ? (
              <p className="empty-state">{t('Mit allen Mitgliedern ausgeglichen.')}</p>
            ) : (
              <ul className="balance-list group-balance-detail-list">
                {selectedMemberTransfers.map((balance) => {
                  const amount = BigInt(balance.amount);
                  const userName =
                    memberNames.get(Number(balance.user_id)) ?? t('Mitglied {0}', balance.user_id);
                  const friendName =
                    memberNames.get(Number(balance.friend_id)) ??
                    t('Mitglied {0}', balance.friend_id);
                  const selectedIsCreditor =
                    amount >= 0n
                      ? Number(balance.user_id) === selectedGroupBalanceMember.id
                      : Number(balance.friend_id) === selectedGroupBalanceMember.id;
                  const otherPerson =
                    Number(balance.user_id) === selectedGroupBalanceMember.id
                      ? friendName
                      : userName;
                  return (
                    <li key={`${balance.user_id}-${balance.friend_id}-${balance.currency}`}>
                      <span>
                        {selectedIsCreditor
                          ? t(
                              '{0} schuldet {1}',
                              otherPerson,
                              selectedGroupBalanceMember.display_name,
                            )
                          : t(
                              '{0} schuldet {1}',
                              selectedGroupBalanceMember.display_name,
                              otherPerson,
                            )}
                      </span>
                      <span className="balance-actions">
                        <strong className={selectedIsCreditor ? 'balance-credit' : 'balance-debit'}>
                          {money(amount < 0n ? -amount : amount, balance.currency)}
                        </strong>
                        <button
                          className="settle-button"
                          type="button"
                          onClick={() => settleBalance(balance)}
                          disabled={busy || Boolean(currentGroup?.archived_at)}
                        >
                          {t('Ausgleichen')}
                        </button>
                      </span>
                    </li>
                  );
                })}
              </ul>
            )}
          </section>
        </div>
      )}
      {balanceDetailMetric && (
        <div
          className="modal-backdrop"
          role="presentation"
          onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
              setBalanceDetailMetric(null);
            }
          }}
        >
          <section
            className="app-modal balance-detail-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="balance-detail-title"
          >
            <div className="modal-heading">
              <div>
                <span className="eyebrow">{t('MEINE BILANZ')}</span>
                <h2 id="balance-detail-title">{t(balanceDetailMetric)}</h2>
              </div>
              <button
                className="icon-button modal-close"
                type="button"
                aria-label={t('Bilanzdetails schließen')}
                autoFocus
                onClick={() => setBalanceDetailMetric(null)}
              >
                <CloseIcon />
              </button>
            </div>
            {personalBalanceDetailsQuery.isLoading ? (
              <p role="status">{t('Bilanzdetails werden geladen …')}</p>
            ) : personalBalanceDetailsQuery.isError ? (
              <p className="error-text" role="alert">
                {t('Bilanzdetails konnten nicht geladen werden.')}
              </p>
            ) : (
              (() => {
                const details = (personalBalanceDetailsQuery.data ?? []).filter((detail) =>
                  balanceDetailMetric === 'Du schuldest'
                    ? detail.direction === 'owe'
                    : balanceDetailMetric === 'Du bekommst'
                      ? detail.direction === 'receive'
                      : true,
                );
                if (!details.length) {
                  return <p className="empty-state">{t('Alles ausgeglichen.')}</p>;
                }
                return (
                  <ul className="balance-detail-list">
                    {details.map((detail) => (
                      <li
                        key={`${detail.group_id}-${detail.person_id}-${detail.currency}-${detail.direction}`}
                      >
                        <strong>{detail.group_name}</strong>
                        <span>
                          {detail.direction === 'owe'
                            ? t('Du schuldest {0}', detail.person_name)
                            : t('{0} schuldet dir', detail.person_name)}
                        </span>
                        <b
                          className={
                            detail.direction === 'owe' ? 'balance-debit' : 'balance-credit'
                          }
                        >
                          {money(detail.amount, detail.currency)}
                        </b>
                        <button
                          className="secondary-button compact-button balance-detail-settle"
                          type="button"
                          onClick={() => settlePersonalBalance(detail)}
                          disabled={busy}
                        >
                          {t('Ausgleichen')}
                        </button>
                      </li>
                    ))}
                  </ul>
                );
              })()
            )}
          </section>
        </div>
      )}
      {transferTargetGroupId !== null && currentGroup && (
        <div
          className="modal-backdrop"
          role="presentation"
          onMouseDown={(event) => {
            if (event.target === event.currentTarget && !busy) {
              setTransferTargetGroupId(null);
            }
          }}
        >
          <section
            className="app-modal balance-transfer-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="balance-transfer-title"
          >
            <div className="modal-heading">
              <div>
                <span className="eyebrow">{t('SALDEN ÜBERTRAGEN')}</span>
                <h2 id="balance-transfer-title">{t('Umschuldung bestätigen')}</h2>
              </div>
              <button
                className="icon-button modal-close"
                type="button"
                aria-label={t('Umschuldung schließen')}
                disabled={busy}
                autoFocus
                onClick={() => setTransferTargetGroupId(null)}
              >
                <CloseIcon />
              </button>
            </div>
            <div className="balance-transfer-summary">
              <strong>{currentGroup.name}</strong>
              <span aria-hidden="true">→</span>
              <strong>{groups.find((group) => group.id === transferTargetGroupId)?.name}</strong>
            </div>
            <p>
              {t(
                'SplitPro gleicht diese Gruppe aus und übernimmt dieselben offenen Beträge in die Zielgruppe. Dafür werden Ausgleichseinträge in beiden Gruppen erstellt. Die persönlichen Gesamtbilanzen bleiben unverändert; es wird kein echtes Geld bewegt.',
              )}
            </p>
            <p className="form-hint">
              {simplifiedBalances.length} {t('Salden · EUR')}
            </p>
            <div className="modal-actions">
              <button
                className="secondary-button"
                type="button"
                disabled={busy}
                onClick={() => setTransferTargetGroupId(null)}
              >
                {t('Abbrechen')}
              </button>
              <button
                className="primary-button"
                type="button"
                disabled={busy}
                onClick={() => void transferGroupBalance()}
              >
                {busy ? t('Wird umgeschuldet …') : t('Umschuldung durchführen')}
              </button>
            </div>
          </section>
        </div>
      )}
      {settlementBalance && settlementGroup && (
        <div
          className="modal-backdrop expense-modal-backdrop"
          role="presentation"
          onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
              setSettlementBalance(null);
              setSettlementGroupId(null);
            }
          }}
        >
          <form
            className="app-modal settlement-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="settlement-title"
            onSubmit={(event) => void saveSettlement(event)}
          >
            <div className="modal-heading">
              <h2 id="settlement-title">{t('Zahlung erfassen')}</h2>
              <button
                className="icon-button modal-close"
                type="button"
                aria-label={t('Dialog schließen')}
                onClick={() => {
                  setSettlementBalance(null);
                  setSettlementGroupId(null);
                }}
              >
                <CloseIcon />
              </button>
            </div>
            <p className="form-hint">
              {t('Gruppe:')} {settlementGroup.name} {t('· Offen:')}{' '}
              {money(
                BigInt(settlementBalance.amount) < 0n
                  ? -BigInt(settlementBalance.amount)
                  : BigInt(settlementBalance.amount),
                settlementBalance.currency,
              )}
            </p>
            <p className="settlement-limit-hint" aria-live="polite">
              {settlementBalancesQuery.isLoading
                ? t('Maximal sinnvoller Betrag wird berechnet …')
                : settlementBalancesQuery.isError
                  ? t('Maximal sinnvoller Betrag gerade nicht verfügbar.')
                  : t(
                      'Maximal sinnvoll: {0}',
                      money(settlementMaxAmount, settlementBalance.currency),
                    )}
            </p>
            {settlementMembersQuery.isError && (
              <p className="error-text" role="alert">
                {t('Gruppenmitglieder konnten nicht geladen werden.')}
              </p>
            )}
            <label htmlFor="settlement-payer">{t('Wer bezahlt?')}</label>
            <select
              id="settlement-payer"
              autoFocus
              value={settlementPayerId}
              onChange={(event) => {
                const nextPayerId = event.target.value;
                setSettlementPayerId(nextPayerId);
                if (nextPayerId === settlementRecipientId) {
                  const replacement = settlementMembers.find(
                    (member) => String(member.id) !== nextPayerId,
                  );
                  setSettlementRecipientId(replacement ? String(replacement.id) : '');
                }
              }}
              required
            >
              {settlementMembers.map((member) => (
                <option key={member.id} value={member.id}>
                  {settlementMemberNames.get(member.id) ?? t('Mitglied {0}', member.id)}
                </option>
              ))}
            </select>
            <label htmlFor="settlement-recipient">{t('Wer erhält das Geld?')}</label>
            <select
              id="settlement-recipient"
              value={settlementRecipientId}
              onChange={(event) => setSettlementRecipientId(event.target.value)}
              required
            >
              {settlementMembers
                .filter((member) => String(member.id) !== settlementPayerId)
                .map((member) => (
                  <option key={member.id} value={member.id}>
                    {settlementMemberNames.get(member.id) ?? t('Mitglied {0}', member.id)}
                  </option>
                ))}
            </select>
            <div className="form-row settlement-amount-row">
              <div>
                <label htmlFor="settlement-amount">{t('Betrag')}</label>
                <input
                  id="settlement-amount"
                  inputMode="decimal"
                  value={settlementAmount}
                  onChange={(event) => {
                    if (isDecimalInput(event.target.value)) {
                      setSettlementAmount(event.target.value);
                    }
                  }}
                  required
                />
              </div>
              <div>
                <label htmlFor="settlement-currency">{t('Währung')}</label>
                <select
                  id="settlement-currency"
                  value={settlementCurrency}
                  onChange={(event) => {
                    const currency = event.target.value;
                    const current = parseAmount(settlementAmount);
                    if (
                      current !== null &&
                      settlementRates?.[currency] &&
                      settlementRates[settlementCurrency]
                    ) {
                      const converted = Math.round(
                        (Number(current) * Number(settlementRates[currency])) /
                          Number(settlementRates[settlementCurrency]),
                      );
                      if (Number.isSafeInteger(converted)) {
                        setSettlementAmount(amountInput(BigInt(converted)));
                      }
                    }
                    setSettlementCurrency(currency);
                  }}
                >
                  {[
                    settlementCurrencyOfBalance,
                    ...(settlementCurrenciesQuery.data ?? [])
                      .filter(
                        (currency) =>
                          currency !== settlementCurrencyOfBalance &&
                          balanceCurrencyRate > 0 &&
                          Number(settlementRates?.[currency]) > 0,
                      )
                      .sort(),
                  ].map((currency) => (
                    <option key={currency} value={currency}>
                      {currency}
                    </option>
                  ))}
                </select>
              </div>
            </div>
            <div className="expense-date-row">
              <label htmlFor="settlement-date">{t('Datum')}</label>
              <input
                className="date-input"
                id="settlement-date"
                type="date"
                value={settlementDate}
                onChange={(event) => setSettlementDate(event.target.value)}
                required
              />
            </div>
            {settlementConvertedPreview !== null && exchangeRatesQuery.data && (
              <p className="form-hint" aria-live="polite">
                {money(settlementConvertedPreview, settlementCurrencyOfBalance)}{' '}
                {t('umgerechnet · EZB-Kurs vom')} {exchangeRatesQuery.data.date}
              </p>
            )}
            <label htmlFor="settlement-comment">{t('Kommentar')}</label>
            <textarea
              id="settlement-comment"
              value={settlementComment}
              onChange={(event) => setSettlementComment(event.target.value)}
              maxLength={4000}
              rows={3}
            />
            {error && (
              <p className="notice error-notice" role="alert">
                {error}
              </p>
            )}
            <div className="modal-actions">
              <button
                className="secondary-button"
                type="button"
                onClick={() => {
                  setSettlementBalance(null);
                  setSettlementGroupId(null);
                }}
                disabled={busy}
              >
                {t('Abbrechen')}
              </button>
              <button
                className="primary-button"
                disabled={
                  busy ||
                  settlementMembersQuery.isLoading ||
                  settlementMembersQuery.isError ||
                  settlementMembers.length < 2
                }
              >
                {busy ? t('Speichert …') : t('Ausgleich speichern')}
              </button>
            </div>
          </form>
        </div>
      )}
    </main>
  );
};

const mount = document.getElementById('splitpro-app');
if (mount) {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { staleTime: 15_000, retry: 1 } },
  });
  document.documentElement.lang = language;
  createRoot(mount).render(
    <QueryClientProvider client={queryClient}>
      <App />
    </QueryClientProvider>,
  );
}
