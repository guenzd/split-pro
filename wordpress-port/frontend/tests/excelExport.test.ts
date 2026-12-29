/* oxlint-disable typescript/no-floating-promises */
import assert from 'node:assert/strict';
import { it } from 'node:test';
import ExcelJS from 'exceljs';
import { type SplitProExport, buildExcelExport } from '../src/excelExport.ts';

it('exports auditable amounts, formula links, and separate totals for each currency', async () => {
  const data: SplitProExport = {
    exported_at: '2026-12-28 10:11:12',
    owner: { wordpress_user_id: 1 },
    groups: [
      { id: 11, name: "Reise / O'Neil: langer Gruppenname mit sehr vielen Zeichen" },
      { id: 12, name: 'Gesamt' },
    ],
    group_members: [
      { group_id: 11, user_id: 1 },
      { group_id: 12, user_id: 1 },
    ],
    people: { '1': 'Alex', '2': 'Historische Person' },
    expenses: [
      {
        group_id: 11,
        id: 'eur',
        name: '=2+2',
        currency: 'EUR',
        paid_by: '1',
        amount: '1001',
        original_amount: null,
        exchange_rate: null,
      },
      {
        group_id: 11,
        id: 'old',
        name: 'Gelöscht',
        currency: 'EUR',
        paid_by: '1',
        amount: '700',
        deleted_at: '2026-12-27',
      },
      {
        group_id: 12,
        id: 'usd',
        name: 'USD Zahlung',
        currency: 'USD',
        paid_by: '2',
        amount: '300',
      },
      { group_id: 12, id: 'eur2', name: 'Ausgabe', currency: 'EUR', paid_by: '2', amount: '800' },
      {
        group_id: null,
        id: 'ungrouped',
        name: 'Ohne Gruppe',
        currency: 'EUR',
        paid_by: '1',
        amount: '1',
      },
    ],
    participants: [
      { expense_id: 'eur', user_id: 1, amount: '199' },
      { expense_id: 'eur', user_id: 2, amount: '-199' },
      { expense_id: 'old', user_id: 1, amount: '350' },
      { expense_id: 'old', user_id: 2, amount: '-350' },
      { expense_id: 'usd', user_id: 1, amount: '-150' },
      { expense_id: 'usd', user_id: 2, amount: '150' },
      { expense_id: 'eur2', user_id: 1, amount: '-400' },
      { expense_id: 'eur2', user_id: 2, amount: '400' },
    ],
    payers: [
      { expense_id: 'eur', user_id: 1, amount: '700' },
      { expense_id: 'eur', user_id: 2, amount: '301' },
    ],
    comments: [{ id: 13, expense_id: 'eur', body: 'Kommentar zur Reise' }],
    attachments: [
      {
        id: 14,
        expense_id: 'eur',
        original_name: 'beleg.pdf',
        download_url: 'https://example.test/receipt',
      },
    ],
    audit_log: [{ id: 15, group_id: 11, expense_id: 'eur', details: 'D'.repeat(33_000) }],
  };

  const built = buildExcelExport(data);
  const reopened = new ExcelJS.Workbook();
  await reopened.xlsx.load(await built.xlsx.writeBuffer());
  assert.equal(reopened.worksheets.length, 3);
  const [overview, group, secondGroup] = reopened.worksheets;
  assert.equal(overview?.name, 'Gesamt');
  assert.equal(secondGroup?.name, 'Gesamt (12)');
  assert.ok(group && group.name.length <= 31 && !group.name.includes('/'));
  assert.ok(overview);

  const firstBooking = group.getColumn('A').values.findIndex((value) => value === 'eur');
  assert.equal(group.getCell(`C${firstBooking}`).value, '=2+2');
  const firstShare = group
    .getColumn('A')
    .values.findIndex((value, row) => value === 'eur' && row > firstBooking);
  assert.equal(group.getCell(`F${firstShare}`).value, 7);
  assert.equal(group.getCell(`G${firstShare}`).value, 5.01);
  assert.deepEqual(group.getCell(`I${firstShare}`).value, {
    formula: `ROUND(F${firstShare}-G${firstShare},2)`,
    result: 1.99,
  });

  const firstBalance =
    group.getColumn('A').values.findIndex((value) => value === 'Gruppensalden') + 2;
  assert.equal(group.getCell(`D${firstBalance}`).result, 1.99);
  assert.equal(group.getCell(`D${firstBalance + 1}`).result, -1.99);
  assert.ok(group.getCell(`D${firstBalance}`).formula.includes('SUMIFS'));
  assert.ok(group.getColumn('E').values.includes('Kommentar zur Reise'));
  assert.ok(
    group
      .getColumn('G')
      .values.some(
        (value) =>
          typeof value === 'object' &&
          value !== null &&
          'hyperlink' in value &&
          value.hyperlink === 'https://example.test/receipt',
      ),
  );
  assert.equal(
    group
      .getColumn('I')
      .values.reduce<number>(
        (sum, value) =>
          typeof value === 'string' && /^D+$/.test(value) ? sum + value.length : sum,
        0,
      ),
    33_000,
  );

  const totalsStart =
    overview.getColumn('A').values.findIndex((value) => value === 'Meine Bilanz') + 2;
  assert.equal(overview.getCell(`C${totalsStart}`).text, 'EUR');
  assert.equal(overview.getCell(`D${totalsStart}`).result, -2.01);
  assert.equal(overview.getCell(`E${totalsStart}`).result, 2.01);
  assert.equal(overview.getCell(`C${totalsStart + 1}`).text, 'USD');
  assert.equal(overview.getCell(`D${totalsStart + 1}`).result, -1.5);
  assert.ok(
    overview
      .getColumn('E')
      .values.some(
        (value) =>
          typeof value === 'object' &&
          value !== null &&
          'formula' in value &&
          value.formula === `'${group.name.replaceAll("'", "''")}'!D${firstBalance}`,
      ),
  );
});
