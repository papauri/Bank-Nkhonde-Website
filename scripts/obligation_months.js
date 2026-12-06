/**
 * Which months of a payments.obligations response a screen may treat as owed.
 *
 * payments.obligations returns all twelve months of the year so a full schedule
 * can be drawn, and every row carries `arrears` = the unpaid amount whether or
 * not the group's cycle ever raised that month. Two server flags settle it:
 *
 *   counts  - inside the cycle AND begun: the only months that are OWED
 *             (what I owe, overdue, totals, "Pay"). The server summary sums
 *             exactly these.
 *   inCycle - inside the cycle window, begun or not: owed months plus later
 *             cycle months that may be paid ahead (next payment, upcoming).
 *             False = never owed: show "Not in cycle", never an amount due.
 *
 * Reading `arrears` without these flags listed January-May of a June-December
 * cycle as 336 days overdue. Nothing here does money arithmetic.
 */

/** @param {Object} ob payments.obligations response */
export function allMonths(ob) {
  return ob && ob.monthlyContributions && Array.isArray(ob.monthlyContributions.months)
    ? ob.monthlyContributions.months
    : [];
}

/** True when the month is owed now (inside the cycle and begun). */
export function isOwedMonth(m) {
  return !!m && m.counts === true;
}

/**
 * True when the month is inside the cycle window, begun or not. A response
 * without `inCycle` (older server) falls back to `counts`, the strict reading.
 */
export function isCycleMonth(m) {
  if (!m) return false;
  if (typeof m.inCycle === "boolean") return m.inCycle || m.counts === true;
  return m.counts === true;
}

/** True when the month is outside the cycle: never owed, "Not in cycle". */
export function isOutOfCycleMonth(m) {
  return !!m && !isCycleMonth(m);
}

/** Months owed now. @param {Object} ob */
export function owedMonths(ob) {
  return allMonths(ob).filter(isOwedMonth);
}

/** Months inside the cycle window (owed now or payable ahead). @param {Object} ob */
export function cycleMonths(ob) {
  return allMonths(ob).filter(isCycleMonth);
}
