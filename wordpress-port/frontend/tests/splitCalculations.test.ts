/* oxlint-disable typescript/no-floating-promises */
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import {
  buildExpenseParticipantBalances,
  calculateExpenseShares,
  parseAmount,
  seedSplitValues,
  splitPayerAmountEvenly,
} from '../src/splitCalculations.ts';
import { maximumUsefulSettlementAmount } from '../src/simplifyBalances.ts';

function allocations(
  total: bigint,
  type: 'EQUAL' | 'PERCENTAGE' | 'SHARE' | 'EXACT',
  values: string[],
) {
  const result = calculateExpenseShares(total, type, values);
  assert.equal(result.ok, true, result.ok ? undefined : result.error);
  return result.ok ? result.allocations : [];
}

describe('parseAmount', () => {
  it('parses whole and fractional euro amounts into exact cents', () => {
    assert.equal(parseAmount('0'), 0n);
    assert.equal(parseAmount('12'), 1200n);
    assert.equal(parseAmount('12,3'), 1230n);
    assert.equal(parseAmount('12.34'), 1234n);
    assert.equal(parseAmount(' 0,01 '), 1n);
  });

  it('rejects signs, empty values, grouping separators, and more than two decimals', () => {
    for (const value of ['', '-1', '+1', '1,234', '1.234,56', '1 000', 'abc']) {
      assert.equal(parseAmount(value), null, `expected ${JSON.stringify(value)} to be invalid`);
    }
  });
});

describe('splitPayerAmountEvenly', () => {
  it('distributes leftover cents deterministically and preserves the total', () => {
    const result = splitPayerAmountEvenly('10,01', ['a', 'b', 'c']);
    assert.deepEqual(result, { a: '3,34', b: '3,34', c: '3,33' });
    assert.equal(
      Object.values(result).reduce((sum, amount) => sum + parseAmount(amount)!, 0n),
      1001n,
    );
  });

  it('leaves selected payer fields empty for zero or invalid totals', () => {
    assert.deepEqual(splitPayerAmountEvenly('0,00', ['a', 'b']), { a: '', b: '' });
    assert.deepEqual(splitPayerAmountEvenly('oops', ['a']), { a: '' });
    assert.deepEqual(splitPayerAmountEvenly('5,00', []), {});
  });
});

describe('seedSplitValues', () => {
  const members = ['a', 'b', 'c', 'd'];
  const selected = ['a', 'c', 'd'];

  it('distributes cents and percentage points only among checked members', () => {
    assert.deepEqual(seedSplitValues('EXACT', '10,01', members, selected), {
      a: '3,34',
      b: '0',
      c: '3,34',
      d: '3,33',
    });
    assert.deepEqual(seedSplitValues('PERCENTAGE', '10,01', members, selected), {
      a: '33,34',
      b: '0',
      c: '33,33',
      d: '33,33',
    });
    assert.deepEqual(seedSplitValues('SHARE', '10,01', members, selected), {
      a: '1',
      b: '0',
      c: '1',
      d: '1',
    });
  });
});

describe('calculateExpenseShares', () => {
  it('splits equal shares and selected members while conserving every cent', () => {
    assert.deepEqual(allocations(2000n, 'EQUAL', ['1', '1', '1']), [667n, 667n, 666n]);
    assert.deepEqual(allocations(1000n, 'EQUAL', ['1', '0', '1']), [500n, 0n, 500n]);
    assert.deepEqual(allocations(1n, 'EQUAL', ['1', '1']), [1n, 0n]);
  });

  it('requires percentages to sum to exactly 100 percent and awards leftover cents fairly', () => {
    assert.deepEqual(allocations(101n, 'PERCENTAGE', ['33,33', '33,33', '33,34']), [34n, 33n, 34n]);
    assert.deepEqual(allocations(1n, 'PERCENTAGE', ['33,33', '33,33', '33,34']), [0n, 0n, 1n]);
    assert.deepEqual(allocations(10000n, 'PERCENTAGE', ['25', '25', '50']), [2500n, 2500n, 5000n]);
  });

  it('splits weighted shares by weight and conserves cents', () => {
    assert.deepEqual(allocations(1000n, 'SHARE', ['1', '2', '3']), [167n, 333n, 500n]);
    assert.deepEqual(allocations(101n, 'SHARE', ['1', '1', '1']), [34n, 34n, 33n]);
  });

  it('uses exact allocations without altering any member amount', () => {
    assert.deepEqual(allocations(200n, 'EXACT', ['1,50', '0,00', '0,50']), [150n, 0n, 50n]);
  });

  it('rejects zero totals, incomplete exact totals, invalid values, and invalid percentages', () => {
    assert.deepEqual(calculateExpenseShares(0n, 'EQUAL', ['1', '1']), {
      ok: false,
      error: 'invalid_total',
    });
    assert.deepEqual(calculateExpenseShares(100n, 'EXACT', ['0,50', '0,25']), {
      ok: false,
      error: 'exact_total_mismatch',
    });
    assert.deepEqual(calculateExpenseShares(100n, 'EXACT', ['-1', '2']), {
      ok: false,
      error: 'invalid_exact_values',
    });
    assert.deepEqual(calculateExpenseShares(100n, 'SHARE', ['1.5', '2']), {
      ok: false,
      error: 'invalid_weights',
    });
    assert.deepEqual(calculateExpenseShares(100n, 'PERCENTAGE', ['25', '25']), {
      ok: false,
      error: 'percentage_total_mismatch',
    });
    assert.deepEqual(calculateExpenseShares(100n, 'EQUAL', ['0', '0']), {
      ok: false,
      error: 'no_selected_members',
    });
    assert.deepEqual(calculateExpenseShares(100n, 'EXACT', ['1,00', '0,00']), {
      ok: false,
      error: 'too_few_members',
    });
  });

  it('conserves totals across a range of cent amounts and uneven weights', () => {
    for (let total = 1n; total <= 250n; total += 1n) {
      for (const [type, values] of [
        ['EQUAL', ['1', '1', '1', '1']],
        ['PERCENTAGE', ['10', '20', '30', '40']],
        ['SHARE', ['1', '2', '3', '4']],
      ] as const) {
        const result = calculateExpenseShares(total, type, [...values]);
        assert.equal(result.ok, true, `${type} failed for ${total} cents`);
        if (result.ok) {
          assert.equal(
            result.allocations.reduce((sum, share) => sum + share, 0n),
            total,
          );
          assert.ok(result.allocations.every((share) => share >= 0n));
        }
      }
    }
  });
});

describe('buildExpenseParticipantBalances', () => {
  it('combines multiple payers with their shares into zero-sum member balances', () => {
    const participants = buildExpenseParticipantBalances(
      [1, 2, 3, 4],
      [500n, 300n, 200n, 0n],
      [
        { user_id: 1, amount: 600n },
        { user_id: 2, amount: 400n },
      ],
      1,
    );
    assert.deepEqual(participants, [
      { user_id: 1, amount: '100' },
      { user_id: 2, amount: '100' },
      { user_id: 3, amount: '-200' },
    ]);
    assert.equal(
      participants.reduce((sum, participant) => sum + BigInt(participant.amount), 0n),
      0n,
    );
  });

  it('keeps the primary payer present even when their net contribution is zero', () => {
    assert.deepEqual(
      buildExpenseParticipantBalances([1, 2], [100n, 0n], [{ user_id: 1, amount: 100n }], 1),
      [{ user_id: 1, amount: '0' }],
    );
  });
});

describe('maximumUsefulSettlementAmount', () => {
  it('uses the smaller net debt or credit for the selected pair and currency', () => {
    const balances = [
      { user_id: '1', friend_id: '2', currency: 'EUR', amount: '-500' },
      { user_id: '3', friend_id: '1', currency: 'EUR', amount: '-200' },
      { user_id: '2', friend_id: '4', currency: 'EUR', amount: '400' },
      { user_id: '1', friend_id: '2', currency: 'USD', amount: '-900' },
    ];

    assert.equal(maximumUsefulSettlementAmount(balances, '1', '2', 'EUR'), 300n);
    assert.equal(maximumUsefulSettlementAmount(balances, '4', '3', 'EUR'), 0n);
    assert.equal(maximumUsefulSettlementAmount(balances, '1', '2', 'USD'), 900n);
  });

  it('returns zero for the same person, missing people, or a zero net side', () => {
    const balances = [{ user_id: '1', friend_id: '2', currency: 'EUR', amount: '-500' }];

    assert.equal(maximumUsefulSettlementAmount(balances, '1', '1', 'EUR'), 0n);
    assert.equal(maximumUsefulSettlementAmount(balances, '', '2', 'EUR'), 0n);
    assert.equal(maximumUsefulSettlementAmount(balances, '2', '1', 'EUR'), 0n);
  });
});
