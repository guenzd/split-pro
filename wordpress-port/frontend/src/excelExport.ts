import ExcelJS, { type CellValue, type Row, type Worksheet } from 'exceljs';
import { t } from './i18n.ts';

type ExportRow = Record<string, string | number | null>;
type GroupRow = ExportRow & { id: string | number; name: string };
type ExpenseRow = ExportRow & { id: string; currency: string; name: string };
type ShareRow = ExportRow & { expense_id: string; user_id: string | number; amount: string };

export interface SplitProExport {
  exported_at: string;
  owner: { wordpress_user_id: string | number };
  groups: GroupRow[];
  group_members: ExportRow[];
  people: Record<string, string>;
  expenses: ExpenseRow[];
  participants: ShareRow[];
  payers: ShareRow[];
  comments: ExportRow[];
  attachments: ExportRow[];
  audit_log: ExportRow[];
}

interface Balance {
  personId: string;
  currency: string;
  cents: bigint;
}

interface GroupBalance extends Balance {
  sheet: string;
  row: number;
}

const moneyFormat = '#,##0.00;[Red]-#,##0.00;0.00';
const amountLimit = 999_999_999_999_999n;

function excelAmount(cents: bigint) {
  if (cents > amountLimit || cents < -amountLimit) {
    throw new Error(
      t('Ein Betrag ist zu groß für die Zahlengenauigkeit von Excel. Nutze dafür den JSON-Export.'),
    );
  }
  return Number(cents) / 100;
}

function formula(expression: string, cents: bigint): ExcelJS.CellFormulaValue {
  return { formula: expression, result: excelAmount(cents) };
}

function groupBy<T>(rows: T[], keyOf: (row: T) => string) {
  const groups = new Map<string, T[]>();
  for (const row of rows) {
    const key = keyOf(row);
    const group = groups.get(key) ?? [];
    group.push(row);
    groups.set(key, group);
  }
  return groups;
}

function balanceKey(personId: string, currency: string) {
  return `${personId}:${currency}`;
}

function addBalance(
  balances: Map<string, Balance>,
  personId: string,
  currency: string,
  cents: bigint,
) {
  const key = balanceKey(personId, currency);
  const balance = balances.get(key) ?? { personId, currency, cents: 0n };
  balance.cents += cents;
  balances.set(key, balance);
}

function title(sheet: Worksheet, text: string) {
  sheet.addRow([text]).font = { bold: true, size: 20, color: { argb: 'FF275740' } };
}

function section(sheet: Worksheet, name: string, columns: string[]) {
  sheet.addRow([]);
  sheet.addRow([t(name)]).font = { bold: true, size: 13, color: { argb: 'FF275740' } };
  const header = sheet.addRow(columns.map((column) => t(column)));
  header.eachCell((cell) => {
    cell.font = { bold: true, color: { argb: 'FFFFFFFF' } };
    cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF315E4A' } };
  });
  header.height = 21;
}

function amounts(row: Row, columns: number[]) {
  columns.forEach((column) => {
    row.getCell(column).numFmt = moneyFormat;
  });
}

// Long audit and recurrence data may exceed Excel's limit per cell.
function addDetailRow(sheet: Worksheet, values: CellValue[]) {
  const overflow: CellValue[][] = [];
  const first = values.map((value, column) => {
    if (typeof value !== 'string' || value.length <= 32_000) {
      return value;
    }
    const chunks = value.match(/[\s\S]{1,16000}/gu) ?? [];
    for (const [index, chunk] of chunks.slice(1).entries()) {
      const row = overflow[index] ?? [t('↳ Fortsetzung')];
      overflow[index] = row;
      row[column] = chunk;
    }
    return chunks[0];
  });
  const row = sheet.addRow(first);
  for (const continuation of overflow) {
    sheet.addRow(continuation);
  }
  return row;
}

function sheetName(group: GroupRow) {
  const suffix = ` (${group.id})`;
  const name = group.name
    // eslint-disable-next-line no-control-regex -- Excel forbids control characters in worksheet names.
    .replace(/[\\/:?*[\]\u0000-\u001f]/g, ' ')
    .trim()
    .replace(/^'+/, '');
  const prefix = name.slice(0, 31 - suffix.length).trim() || 'Gruppe';
  return prefix + suffix;
}

function quotedSheet(name: string) {
  return `'${name.replaceAll("'", "''")}'`;
}

export function buildExcelExport(data: SplitProExport): ExcelJS.Workbook {
  const workbook = new ExcelJS.Workbook();
  workbook.creator = 'SplitPro';
  workbook.calcProperties.fullCalcOnLoad = true;
  const overview = workbook.addWorksheet(t('Gesamt'), { views: [{ state: 'frozen', ySplit: 1 }] });
  const people = (id: string) => data.people[id] ?? t('Mitglied {0}', id);
  const expensesByGroup = groupBy(data.expenses, (expense) => String(expense.group_id));
  const membersByGroup = groupBy(data.group_members, (member) => String(member.group_id));
  const auditByGroup = groupBy(data.audit_log, (event) => String(event.group_id));
  const participants = groupBy(data.participants, (share) => share.expense_id);
  const payers = groupBy(data.payers, (share) => share.expense_id);
  const comments = groupBy(data.comments, (comment) => String(comment.expense_id));
  const attachments = groupBy(data.attachments, (attachment) => String(attachment.expense_id));
  const groupBalances: GroupBalance[] = [];
  const totalBalances = new Map<string, Balance>();

  for (const group of data.groups) {
    const sheet = workbook.addWorksheet(sheetName(group), {
      views: [{ state: 'frozen', ySplit: 1 }],
    });
    sheet.columns = [
      30, 29, 34, 20, 32, 29, 24, 21, 21, 24, 24, 26, 24, 24, 31, 31, 24, 32, 32, 32, 38,
    ].map((width) => ({ width }));
    title(sheet, group.name);
    sheet.addRow([
      t('Gruppen-ID'),
      String(group.id),
      t('Eingabewährung'),
      group.default_currency,
      t('Kürzel'),
      group.avatar_text,
    ]);
    sheet.addRow([t('Erstellt (UTC)'), group.created_at, t('Archiviert (UTC)'), group.archived_at]);
    if (group.default_split) {
      addDetailRow(sheet, [t('Standardaufteilung'), JSON.stringify(group.default_split)]);
    }
    const expenses = expensesByGroup.get(String(group.id)) ?? [];
    const members = membersByGroup.get(String(group.id)) ?? [];
    const balances = new Map<string, Balance>();
    const bookedPeople = new Set<string>();
    const balanceLink = sheet.addRow([]).getCell(1);

    section(sheet, 'Buchungen', [
      'Buchungs-ID',
      'Datum (UTC)',
      'Beschreibung',
      'Währung',
      'Betrag',
      'Status',
      'Aufteilung',
      'Hauptzahler-ID',
      'Hauptzahler',
      'Erfasst von (ID)',
      'Originalbetrag',
      'Originalwährung',
      'Wechselkurs',
      'Kursdatum',
      'Wiederholung',
      'Nächste Buchung (UTC)',
      'Kategorie',
      'Datenquelle',
      'Quell-ID',
      t('Erstellt (UTC)'),
      'Aktualisiert (UTC)',
      'Gelöscht (UTC)',
      'Serien-ID',
      'Serientermin (UTC)',
      'Serienvorlage',
    ]);
    const bookingRows = new Map<string, number>();
    for (const expense of expenses) {
      const row = addDetailRow(sheet, [
        expense.id,
        expense.expense_date,
        expense.name,
        expense.currency,
        excelAmount(BigInt(expense.amount ?? 0)),
        expense.deleted_at ? t('Gelöscht') : t('Aktiv'),
        expense.split_type,
        String(expense.paid_by),
        people(String(expense.paid_by)),
        String(expense.added_by),
        expense.original_amount == null ? null : excelAmount(BigInt(expense.original_amount ?? 0)),
        expense.original_currency,
        expense.exchange_rate == null ? null : Number(expense.exchange_rate),
        expense.exchange_rate_date,
        expense.repeat_interval,
        expense.next_repeat,
        expense.category,
        expense.source_system,
        expense.source_id,
        expense.created_at,
        expense.updated_at,
        expense.deleted_at,
        expense.recurring_id,
        expense.recurrence_at,
        expense.recurrence_template,
      ]);
      amounts(row, [5, 11]);
      bookingRows.set(expense.id, row.number);
    }

    section(sheet, 'Aufteilung und Salden je Buchung', [
      'Buchungs-ID',
      'Beschreibung',
      'Mitglied',
      'Währung',
      'Mitglieds-ID',
      'Bezahlt',
      'Eigener Anteil',
      'Gebuchter Saldo',
      'Berechneter Saldo',
      'Für Gruppenbilanz',
    ]);
    const ledgerStart = sheet.rowCount + 1;
    for (const expense of expenses) {
      const booking = bookingRows.get(expense.id)!;
      const signed = new Map(
        (participants.get(expense.id) ?? []).map((share) => [
          String(share.user_id),
          BigInt(share.amount),
        ]),
      );
      const contributions = new Map(
        (payers.get(expense.id) ?? []).map((share) => [
          String(share.user_id),
          BigInt(share.amount),
        ]),
      );
      if (contributions.size === 0) {
        contributions.set(String(expense.paid_by), BigInt(expense.amount ?? 0));
      }
      for (const id of new Set([...signed.keys(), ...contributions.keys()])) {
        const paid = contributions.get(id) ?? 0n;
        const net = signed.get(id) ?? 0n;
        const included = expense.deleted_at ? 0n : net;
        addBalance(balances, id, expense.currency, included);
        bookedPeople.add(id);
        const row = sheet.rowCount + 1;
        amounts(
          sheet.addRow([
            expense.id,
            expense.name,
            people(id),
            expense.currency,
            id,
            excelAmount(paid),
            excelAmount(paid - net),
            excelAmount(net),
            formula(`ROUND(F${row}-G${row},2)`, net),
            formula(`IF($F$${booking}="${t('Aktiv')}",I${row},0)`, included),
          ]),
          [6, 7, 8, 9, 10],
        );
      }
    }
    const ledgerEnd = Math.max(ledgerStart, sheet.rowCount);

    for (const member of members) {
      const id = String(member.user_id);
      if (!bookedPeople.has(id)) {
        addBalance(balances, id, 'EUR', 0n);
      }
    }
    balanceLink.value = {
      text: t('Zu den Gruppensalden'),
      hyperlink: `#${quotedSheet(sheet.name)}!A${sheet.rowCount + 2}`,
    };
    balanceLink.font = { color: { argb: 'FF275740' }, underline: true };
    section(sheet, 'Gruppensalden', [
      'Mitglied',
      'Mitglieds-ID',
      'Währung',
      'Saldo',
      'Schuldet',
      'Bekommt',
    ]);
    for (const balance of balances.values()) {
      const row = sheet.rowCount + 1;
      const { personId, currency, cents } = balance;
      amounts(
        sheet.addRow([
          people(personId),
          personId,
          currency,
          formula(
            `ROUND(SUMIFS($J$${ledgerStart}:$J$${ledgerEnd},$E$${ledgerStart}:$E$${ledgerEnd},B${row},$D$${ledgerStart}:$D$${ledgerEnd},C${row}),2)`,
            cents,
          ),
          formula(`MAX(0,-D${row})`, cents < 0n ? -cents : 0n),
          formula(`MAX(0,D${row})`, cents > 0n ? cents : 0n),
        ]),
        [4, 5, 6],
      );
      groupBalances.push({ ...balance, sheet: sheet.name, row });
      addBalance(totalBalances, personId, currency, cents);
    }

    section(sheet, 'Gruppenmitglieder', ['Mitglied', 'Mitglieds-ID', 'Beigetreten (UTC)']);
    for (const member of members) {
      sheet.addRow([people(String(member.user_id)), String(member.user_id), member.joined_at]);
    }
    section(sheet, 'Kommentare', ['Kommentar-ID', 'Buchungs-ID', 'Autor', 'Datum (UTC)', 'Text']);
    for (const expense of expenses) {
      for (const comment of comments.get(expense.id) ?? []) {
        addDetailRow(sheet, [
          String(comment.id),
          expense.id,
          comment.author_name,
          comment.created_at,
          comment.body,
        ]);
      }
    }
    section(sheet, 'Belege', [
      'Beleg-ID',
      'Buchungs-ID',
      'Dateiname',
      'Dateityp',
      'Größe (Byte)',
      'Datum (UTC)',
      'Geschützter Link',
    ]);
    for (const expense of expenses) {
      for (const attachment of attachments.get(expense.id) ?? []) {
        const url = String(attachment.web_download_url ?? attachment.download_url ?? '');
        sheet.addRow([
          String(attachment.id),
          expense.id,
          attachment.original_name,
          attachment.mime_type,
          Number(attachment.file_size),
          attachment.created_at,
          /^https?:\/\//i.test(url) ? { text: t('Beleg öffnen'), hyperlink: url } : url,
        ]);
      }
    }
    section(sheet, 'Änderungsprotokoll', [
      'Eintrags-ID',
      'Buchungs-ID',
      'Datum (UTC)',
      'Autor',
      'Autor-ID',
      'Aktion',
      'Änderung',
      'Kommentar',
      'Details',
    ]);
    for (const event of auditByGroup.get(String(group.id)) ?? []) {
      addDetailRow(sheet, [
        String(event.id),
        event.expense_id,
        event.created_at,
        event.actor_name,
        String(event.actor_user_id ?? ''),
        event.action,
        event.summary,
        event.comment,
        event.details,
      ]);
    }
  }

  overview.columns = [35, 32, 17, 15, 20, 20, 20].map((width) => ({ width }));
  title(overview, t('Gesamtbilanz'));
  overview.addRow([t('Exportiert (UTC)'), data.exported_at]);
  overview.addRow([
    t('Positive Salden sind Guthaben. Beträge werden je Währung separat summiert.'),
  ]);
  const ownerId = String(data.owner.wordpress_user_id);
  if (!groupBalances.length) {
    addBalance(totalBalances, ownerId, 'EUR', 0n);
  }
  const balances = [...totalBalances.values()];
  const ownBalances = balances.filter((balance) => balance.personId === ownerId);
  section(overview, 'Meine Bilanz', [
    'Mitglied',
    'Mitglieds-ID',
    'Währung',
    'Saldo',
    'Schuldet',
    'Bekommt',
  ]);
  const ownRows = ownBalances.map((balance) => ({ balance, row: overview.addRow([]) }));
  section(overview, 'Gesamtsaldo je Person', [
    'Mitglied',
    'Mitglieds-ID',
    'Währung',
    'Saldo',
    'Schuldet',
    'Bekommt',
  ]);
  const totalRows = balances.map((balance) => ({ balance, row: overview.addRow([]) }));
  section(overview, 'Gruppensalden als Berechnungsgrundlage', [
    'Gruppenblatt',
    'Mitglied',
    'Mitglieds-ID',
    'Währung',
    'Saldo',
  ]);
  const groupStart = overview.rowCount + 1;
  for (const balance of groupBalances) {
    amounts(
      overview.addRow([
        balance.sheet,
        people(balance.personId),
        balance.personId,
        balance.currency,
        formula(`${quotedSheet(balance.sheet)}!D${balance.row}`, balance.cents),
      ]),
      [5],
    );
  }
  const groupEnd = Math.max(groupStart, overview.rowCount);
  for (const { balance, row } of [...ownRows, ...totalRows]) {
    const { personId, currency, cents } = balance;
    const index = row.number;
    row.values = [
      people(personId),
      personId,
      currency,
      formula(
        `ROUND(SUMIFS($E$${groupStart}:$E$${groupEnd},$C$${groupStart}:$C$${groupEnd},B${index},$D$${groupStart}:$D$${groupEnd},C${index}),2)`,
        cents,
      ),
      formula(`MAX(0,-D${index})`, cents < 0n ? -cents : 0n),
      formula(`MAX(0,D${index})`, cents > 0n ? cents : 0n),
    ];
    amounts(row, [4, 5, 6]);
  }
  return workbook;
}

export async function createExcelFile(data: SplitProExport) {
  const workbook = buildExcelExport(data);
  const bytes = new Uint8Array(await workbook.xlsx.writeBuffer());
  const timestamp = new Date().toISOString().slice(0, 19).replaceAll(':', '-');
  return {
    filename: `splitpro-export-${timestamp}Z.xlsx`,
    blob: new Blob([bytes], {
      type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    }),
  };
}
