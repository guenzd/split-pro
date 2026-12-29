SELECT
  CASE WHEN p.user_id < e.paid_by THEN p.user_id ELSE e.paid_by END AS user_id,
  CASE WHEN p.user_id < e.paid_by THEN e.paid_by ELSE p.user_id END AS friend_id,
  e.group_id,
  e.currency,
  SUM(CASE WHEN p.user_id < e.paid_by THEN p.amount ELSE -p.amount END) AS amount
FROM {prefix}splitpro_expense_participants p
JOIN {prefix}splitpro_expenses e ON e.id = p.expense_id
WHERE p.user_id <> e.paid_by
  AND e.deleted_at IS NULL
  AND e.expense_date >= :from_at
  AND e.expense_date < :until_at
GROUP BY
  CASE WHEN p.user_id < e.paid_by THEN p.user_id ELSE e.paid_by END,
  CASE WHEN p.user_id < e.paid_by THEN e.paid_by ELSE p.user_id END,
  e.group_id,
  e.currency
HAVING SUM(CASE WHEN p.user_id < e.paid_by THEN p.amount ELSE -p.amount END) <> 0
ORDER BY user_id, friend_id, group_id, currency;
