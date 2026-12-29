export interface GroupBalance {
  user_id: string;
  friend_id: string;
  currency: string;
  amount: string;
}

/** Maximum safe transfer between a debtor and creditor, based on their net group balances. */
export function maximumUsefulSettlementAmount(
  balances: GroupBalance[],
  payerId: string,
  recipientId: string,
  currency: string,
): bigint {
  if (!payerId || !recipientId || payerId === recipientId || !currency) {
    return 0n;
  }

  let payerNet = 0n;
  let recipientNet = 0n;
  for (const balance of balances) {
    if (balance.currency !== currency) {
      continue;
    }
    const amount = BigInt(balance.amount);
    if (balance.user_id === payerId) {
      payerNet += amount;
    } else if (balance.friend_id === payerId) {
      payerNet -= amount;
    }
    if (balance.user_id === recipientId) {
      recipientNet += amount;
    } else if (balance.friend_id === recipientId) {
      recipientNet -= amount;
    }
  }

  if (payerNet >= 0n || recipientNet <= 0n) {
    return 0n;
  }
  const payerDebt = -payerNet;
  return payerDebt < recipientNet ? payerDebt : recipientNet;
}

/** Replace pairwise debts with direct transfers between net debtors and creditors. */
export function simplifyGroupBalances(balances: GroupBalance[]): GroupBalance[] {
  const netByCurrency = new Map<string, Map<string, bigint>>();
  for (const balance of balances) {
    let net = netByCurrency.get(balance.currency);
    if (!net) {
      net = new Map();
      netByCurrency.set(balance.currency, net);
    }
    const amount = BigInt(balance.amount);
    net.set(balance.user_id, (net.get(balance.user_id) ?? 0n) + amount);
    net.set(balance.friend_id, (net.get(balance.friend_id) ?? 0n) - amount);
  }

  const simplified: GroupBalance[] = [];
  for (const [currency, memberNet] of netByCurrency) {
    const creditors = [...memberNet]
      .filter(([, amount]) => amount > 0n)
      .sort((left, right) => (left[1] > right[1] ? -1 : left[1] < right[1] ? 1 : 0));
    const debtors = [...memberNet]
      .filter(([, amount]) => amount < 0n)
      .sort((left, right) => (left[1] < right[1] ? -1 : left[1] > right[1] ? 1 : 0));

    let debtorIndex = 0;
    let creditorIndex = 0;
    while (debtorIndex < debtors.length && creditorIndex < creditors.length) {
      const [debtorId, debt] = debtors[debtorIndex]!;
      const [creditorId, credit] = creditors[creditorIndex]!;
      const amount = debt + credit;
      const transfer = amount < 0n ? credit : -debt;
      const userId = Number(debtorId) < Number(creditorId) ? debtorId : creditorId;
      const friendId = Number(debtorId) < Number(creditorId) ? creditorId : debtorId;
      const signedAmount = userId === creditorId ? transfer : -transfer;
      simplified.push({
        user_id: userId,
        friend_id: friendId,
        currency,
        amount: signedAmount.toString(),
      });
      debtors[debtorIndex] = [debtorId, amount < 0n ? amount : 0n];
      creditors[creditorIndex] = [creditorId, amount > 0n ? amount : 0n];
      if (debtors[debtorIndex]![1] === 0n) {
        debtorIndex += 1;
      }
      if (creditors[creditorIndex]![1] === 0n) {
        creditorIndex += 1;
      }
    }
  }
  return simplified;
}
