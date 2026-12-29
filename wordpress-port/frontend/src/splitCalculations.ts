export type ExpenseSplitType = 'EQUAL' | 'PERCENTAGE' | 'SHARE' | 'EXACT';

export type AllocationErrorCode =
  | 'invalid_total'
  | 'invalid_exact_values'
  | 'exact_total_mismatch'
  | 'invalid_weights'
  | 'percentage_total_mismatch'
  | 'no_selected_members'
  | 'too_few_members';

export type AllocationResult =
  | { ok: true; allocations: bigint[] }
  | { ok: false; error: AllocationErrorCode };

export interface PayerContribution {
  user_id: number;
  amount: bigint;
}

export interface ExpenseParticipantBalance {
  user_id: number;
  amount: string;
}

export function parseAmount(value: string): bigint | null {
  const match = /^(\d+)(?:[.,](\d{1,2}))?$/.exec(value.trim());
  if (!match || !match[1]) {
    return null;
  }
  return BigInt(match[1]) * 100n + BigInt((match[2] ?? '').padEnd(2, '0') || '0');
}

export function amountInput(value: string | bigint): string {
  const cents = BigInt(value);
  return `${cents / 100n},${String(cents % 100n).padStart(2, '0')}`;
}

export function splitPayerAmountEvenly(amount: string, payerIds: string[]): Record<string, string> {
  const total = parseAmount(amount);
  if (total === null || total <= 0n || payerIds.length === 0) {
    return Object.fromEntries(payerIds.map((id) => [id, '']));
  }
  const count = BigInt(payerIds.length);
  const base = total / count;
  const remainder = total % count;
  return Object.fromEntries(
    payerIds.map((id, index) => [id, amountInput(base + (BigInt(index) < remainder ? 1n : 0n))]),
  );
}

export function seedSplitValues(
  type: ExpenseSplitType,
  total: string,
  memberIds: string[],
  selectedIds: string[],
): Record<string, string> {
  const values =
    type === 'EXACT' || type === 'PERCENTAGE'
      ? splitPayerAmountEvenly(type === 'PERCENTAGE' ? '100' : total, selectedIds)
      : Object.fromEntries(selectedIds.map((id) => [id, '1']));
  return Object.fromEntries(memberIds.map((id) => [id, values[id] ?? '0']));
}

export function calculateExpenseShares(
  total: bigint,
  splitType: ExpenseSplitType,
  memberValues: string[],
): AllocationResult {
  if (total <= 0n) {
    return { ok: false, error: 'invalid_total' };
  }
  if (memberValues.length < 2) {
    return { ok: false, error: 'too_few_members' };
  }

  if (splitType === 'EXACT') {
    const allocations = memberValues.map((value) => parseAmount(value));
    if (allocations.some((amount) => amount === null)) {
      return { ok: false, error: 'invalid_exact_values' };
    }
    const exact = allocations.map((amount) => amount ?? 0n);
    if (exact.some((amount) => amount < 0n)) {
      return { ok: false, error: 'invalid_exact_values' };
    }
    if (exact.reduce((sum, amount) => sum + amount, 0n) !== total) {
      return { ok: false, error: 'exact_total_mismatch' };
    }
    if (exact.filter((amount) => amount > 0n).length < 2) {
      return { ok: false, error: 'too_few_members' };
    }
    return { ok: true, allocations: exact };
  }

  const weights = memberValues.map((value) => {
    if (splitType === 'EQUAL') {
      return value === '0' ? 0n : 1n;
    }
    if (splitType === 'PERCENTAGE') {
      return parseAmount(value) ?? -1n;
    }
    return /^\d+$/.test(value) ? BigInt(value) : -1n;
  });
  if (weights.some((weight) => weight < 0n)) {
    return { ok: false, error: 'invalid_weights' };
  }

  const weightTotal = weights.reduce((sum, weight) => sum + weight, 0n);
  if (splitType === 'PERCENTAGE' && weightTotal !== 10000n) {
    return { ok: false, error: 'percentage_total_mismatch' };
  }
  if (weightTotal === 0n) {
    return { ok: false, error: 'no_selected_members' };
  }
  if (weights.filter((weight) => weight > 0n).length < 2) {
    return { ok: false, error: 'too_few_members' };
  }

  const products = weights.map((weight) => total * weight);
  const allocations = products.map((product) => product / weightTotal);
  let remainder = total - allocations.reduce((sum, allocation) => sum + allocation, 0n);
  const remainderOrder = weights
    .map((weight, index) => ({ index, fraction: products[index]! % weightTotal, weight }))
    .filter((entry) => entry.weight > 0n)
    .sort((left, right) => {
      if (left.fraction === right.fraction) {
        return left.index - right.index;
      }
      return left.fraction > right.fraction ? -1 : 1;
    });
  for (let index = 0; remainder > 0n; index += 1) {
    const target = remainderOrder[index % remainderOrder.length]!.index;
    const currentAllocation = allocations[target] ?? 0n;
    allocations[target] = currentAllocation + 1n;
    remainder -= 1n;
  }

  return { ok: true, allocations };
}

export function buildExpenseParticipantBalances(
  memberIds: number[],
  allocations: bigint[],
  payerContributions: PayerContribution[],
  primaryPayerId: number,
): ExpenseParticipantBalance[] {
  const contributionByUser = new Map(
    payerContributions.map((contribution) => [contribution.user_id, contribution.amount]),
  );
  return memberIds.flatMap((userId, index) => {
    const share = allocations[index] ?? 0n;
    const paid = contributionByUser.get(userId) ?? 0n;
    if (share === 0n && paid === 0n && userId !== primaryPayerId) {
      return [];
    }
    return [{ user_id: userId, amount: (paid - share).toString() }];
  });
}
