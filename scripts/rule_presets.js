/**
 * Group rule presets offered by the onboarding wizard (LAUNCH_PLAN P3-7 + D7).
 *
 * Each preset is a realistic starting rulebook for a common Malawian savings
 * group. The rule keys are EXACTLY the rules.update field names
 * (api/handlers/rules.php::update_rules); money and rates are 2-decimal
 * strings, never floats, so the server's money_to_minor() parses them exactly.
 *
 * Dated rules (seed due date, cycle start/end) cannot be fixed in advance, so a
 * preset carries a `calendar` of month-day values and presetRulesPayload()
 * builds the dates for the coming cycle year when it is called.
 *
 * No DOM access at module level: this file is also imported by node in
 * tests/db/PresetsTest.php. The wizard passes its own `document` in.
 */

/** Recursively freeze so no caller can change a preset in place. */
function deepFreeze(obj) {
  Object.values(obj).forEach((v) => {
    if (v && typeof v === "object") deepFreeze(v);
  });
  return Object.freeze(obj);
}

export const PRESETS = deepFreeze({
  money_masters: {
    label: "Money Masters (large seed money, short loans)",
    summary:
      "Each member puts in MWK 1,000,000 seed money by 5 January and borrows at 15% a month on the " +
      "reducing balance, repaid within 2 months (3 months for MWK 500,000 or more); the group shares out in December.",
    groupFields: {maxMembers: 30},
    // Month-day values; the year is chosen by presetRulesPayload().
    calendar: {seedMoneyDueDate: "01-05", cycleDurationStartDate: "01-01", cycleDurationEndDate: "12-10"},
    rules: {
      seedMoneyRequired: true,
      seedMoneyAmount: "1000000.00",
      // The rulebook has no monthly contribution: the seed is each member's share.
      monthlyContributionRequired: false,
      serviceFeeRequired: false,
      // No late-contribution fine (the loan late fee covers lateness); the chair can add one in Manage Rules.
      contributionPenaltyEnabled: false,
      cycleDurationMonths: 11,
      lastLoanMonth: 10,
      loanRepaymentDayOfMonth: 5,
      loanInterestRateMonth1: "15.00",
      loanInterestRateMonth2: "15.00",
      loanInterestRateMonth3: "15.00",
      loanInterestCalculationMethod: "reduced_balance",
      loanTermBandEnabled: true,
      loanTermBandThreshold: "500000.00",
      loanTermBandLowerMaxMonths: 2,
      loanTermBandUpperMaxMonths: 3,
      loanPenaltyEnabled: true,
      loanPenaltyType: "fixed",
      loanPenaltyPeriod: "day",
      loanPenaltyDailyAmount: "5000.00",
      guarantorsRequired: true,
      guarantorsMinCount: 1,
      guarantorsMaxCount: 2,
      loanRulesRequireCollateral: true,
      minMembershipMonths: 6,
      // D1 (owner 2026-12-07): own savings back + an equal share of interest and penalties.
      shareOutReturnsCapital: true,
      shareOutInterestMethod: "split_equally",
      shareOutPenalties: true,
      exitPayoutPolicy: "principal_only",
      overdueLoanPolicy: "rollover",
      loanMaxSavingsMultiple: "1.00",
      loansEnabled: true,
    },
  },
  vsla: {
    label: "Village Savings and Loan (VSLA)",
    summary:
      "Members save MWK 10,000 every month, can borrow up to 3 times their savings at 10% a month " +
      "for up to 3 months, pay MWK 5,000 a year into the social fund (welfare, not refunded), " +
      "and share out after 12 months.",
    groupFields: {maxMembers: 25},
    calendar: null,
    rules: {
      seedMoneyRequired: false,
      monthlyContributionRequired: true,
      monthlyContributionAmount: "10000.00",
      loansEnabled: true,
      // Social (welfare) fund: the once-per-cycle, non-refundable service fee.
      serviceFeeRequired: true,
      // No late-contribution fine (the loan late fee covers lateness); the chair can add one in Manage Rules.
      contributionPenaltyEnabled: false,
      serviceFeeAmount: "5000.00",
      loanInterestRateMonth1: "10.00",
      loanInterestRateMonth2: "10.00",
      loanInterestRateMonth3: "10.00",
      loanInterestCalculationMethod: "flat_rate",
      loanPenaltyEnabled: true,
      loanPenaltyType: "fixed",
      loanPenaltyPeriod: "month",
      loanPenaltyMonthlyAmount: "2000.00",
      cycleDurationMonths: 12,
      loanTermBandEnabled: true,
      loanTermBandThreshold: "0.00",
      loanTermBandLowerMaxMonths: 3,
      loanTermBandUpperMaxMonths: 3,
      loanMaxSavingsMultiple: "3.00",
      // D1 (owner 2026-12-07): own savings back + an equal share of interest and penalties.
      shareOutReturnsCapital: true,
      shareOutInterestMethod: "split_equally",
      shareOutPenalties: true,
      exitPayoutPolicy: "principal_plus_share",
      overdueLoanPolicy: "keep_on_loan",
      minMembershipMonths: 3,
    },
  },
  savings_club: {
    label: "Savings club (no loans)",
    summary:
      "Members save MWK 20,000 every month, the group gives no loans, and it shares out after 12 months.",
    groupFields: {maxMembers: 50},
    calendar: null,
    rules: {
      seedMoneyRequired: false,
      monthlyContributionRequired: true,
      monthlyContributionAmount: "20000.00",
      serviceFeeRequired: false,
      // No late-contribution fine (the loan late fee covers lateness); the chair can add one in Manage Rules.
      contributionPenaltyEnabled: false,
      cycleDurationMonths: 12,
      loansEnabled: false,
      forcedLoansEnabled: false,
      loanPenaltyEnabled: false,
      // D1 (owner 2026-12-07): own savings back + an equal share of interest and penalties.
      shareOutReturnsCapital: true,
      shareOutInterestMethod: "split_equally",
      shareOutPenalties: true,
      exitPayoutPolicy: "principal_plus_share",
      minMembershipMonths: 0,
    },
  },
});

function getPreset(presetKey) {
  if (!Object.prototype.hasOwnProperty.call(PRESETS, presetKey)) {
    throw new Error(`Unknown rule preset: ${presetKey}`);
  }
  return PRESETS[presetKey];
}

const pad2 = (n) => String(n).padStart(2, "0");

/**
 * The year of the coming cycle, from the LOCAL calendar date of `now` (never
 * toISOString(), which is UTC and can land on the previous day in Malawi).
 * Strictly after the seed due month-day means that date has passed this
 * year, so the cycle is next year; on the due date itself it is this year.
 */
function comingCycleYear(now, dueMonthDay) {
  const [dueMonth, dueDay] = dueMonthDay.split("-").map(Number);
  const month = now.getMonth() + 1;
  const day = now.getDate();
  const afterDue = month > dueMonth || (month === dueMonth && day > dueDay);
  return now.getFullYear() + (afterDue ? 1 : 0);
}

/**
 * The rules.update body for a preset (add `groupId` before posting).
 * @param {string} presetKey one of the PRESETS keys
 * @param {Date} [now] the "today" the cycle year is worked out from
 * @returns {object} a fresh object; changing it never changes PRESETS
 */
export function presetRulesPayload(presetKey, now = new Date()) {
  const preset = getPreset(presetKey);
  if (!(now instanceof Date) || Number.isNaN(now.getTime())) {
    throw new Error("presetRulesPayload: now must be a valid Date.");
  }
  const payload = {...preset.rules};
  const cal = preset.calendar;
  if (cal) {
    // One year for all three dates, keyed off the seed due date.
    const year = comingCycleYear(now, cal.seedMoneyDueDate);
    for (const [field, monthDay] of Object.entries(cal)) {
      payload[field] = `${year}-${monthDay}`;
    }
  }
  return payload;
}

/**
 * "1000000.00" -> "1,000,000" for the wizard's currency inputs. Those inputs
 * hold whole kwacha only (registration_sql.js strips every non-digit), so a
 * value with tambala would be multiplied by 100: refuse it instead.
 */
function toWholeCurrencyText(amount) {
  const m = /^(\d+)\.(\d{2})$/.exec(String(amount));
  if (!m || m[2] !== "00") {
    throw new Error(`Preset amount ${amount} cannot be shown in a whole-kwacha input.`);
  }
  const whole = m[1].replace(/^0+(?=\d)/, "");
  return whole.replace(/\B(?=(\d{3})+(?!\d))/g, ",");
}

/*
 * Rule key -> wizard input (pages/admin_registration.html). `saved` = the
 * current save path (scripts/registration_sql.js submit handler) reads this
 * input and sends it to rules.update. Inputs with saved:false are filled so
 * the chairperson sees the rule, but the rule still has to be sent from
 * presetRulesPayload() at save time.
 * Deliberately NOT mapped: the penaltyType radios and dailyPenaltyFixed are the
 * CONTRIBUTION penalty (sent as contributionPenaltyDailyAmount); contributionDueDay
 * is the contribution day, not loanRepaymentDayOfMonth.
 */
const FORM_FIELDS = {
  seedMoneyAmount: {id: "seedMoney", kind: "currency", saved: true},
  monthlyContributionAmount: {id: "monthlyContribution", kind: "currency", saved: true},
  serviceFeeAmount: {id: "serviceFee", kind: "currency", saved: true},
  contributionPenaltyEnabled: {id: "contributionPenaltyEnabled", kind: "checkbox", saved: true},
  loanInterestRateMonth1: {id: "interestRateMonth1", kind: "text", saved: true},
  loanInterestRateMonth2: {id: "interestRateMonth2", kind: "text", saved: true},
  loanInterestRateMonth3: {id: "interestRateMonth3", kind: "text", saved: true},
  loanPenaltyEnabled: {id: "loanPenaltyEnabled", kind: "checkbox", saved: true},
  seedMoneyDueDate: {id: "seedMoneyDueDate", kind: "text", saved: false},
  cycleDurationStartDate: {id: "cycleStartDate", kind: "text", saved: false},
  cycleDurationMonths: {id: "cycleLength", kind: "select", saved: false},
  loanInterestCalculationMethod: {id: "interestMethod", kind: "select", saved: false},
  loanRulesRequireCollateral: {id: "requireCollateral", kind: "checkbox", saved: false},
  guarantorsRequired: {id: "requireGuarantor", kind: "checkbox", saved: false},
};

const GROUP_FORM_FIELDS = {
  maxMembers: {id: "maxMembers", kind: "text"},
};

function fire(doc, el, type) {
  const View = doc && doc.defaultView;
  if (View && typeof View.Event === "function" && typeof el.dispatchEvent === "function") {
    el.dispatchEvent(new View.Event(type, {bubbles: true}));
  }
}

/** Set one input; returns false when the value cannot be shown exactly. */
function setInput(doc, el, kind, value) {
  rememberPageValue(el, kind);
  if (kind === "checkbox") {
    el.checked = value === true;
  } else if (kind === "select") {
    const text = String(value);
    const options = Array.from(el.options || []);
    if (!options.some((o) => o.value === text)) return false;
    el.value = text;
  } else if (kind === "currency") {
    el.value = toWholeCurrencyText(value);
  } else {
    el.value = String(value);
  }
  fire(doc, el, "input");
  fire(doc, el, "change");
  return true;
}

/*
 * What each input held before any preset touched it. Restored (rather than the
 * HTML default) because the page fills some inputs on load, e.g. the required
 * cycleStartDate, which an HTML-default reset would blank.
 */
const pageValues = new WeakMap();

function rememberPageValue(el, kind) {
  if (!pageValues.has(el)) pageValues.set(el, kind === "checkbox" ? !!el.checked : el.value);
}

/** Put an input back to its pre-preset value (so a previous preset leaves nothing behind). */
function resetInput(doc, el, kind) {
  if (!pageValues.has(el)) return; // never touched by a preset: already the page's value
  const original = pageValues.get(el);
  if (kind === "checkbox") {
    el.checked = original;
  } else {
    el.value = original;
  }
  fire(doc, el, "input");
  fire(doc, el, "change");
}

/**
 * Fill the wizard with a preset. Inputs the preset does not set go back to
 * their page default.
 * @param {string} presetKey one of the PRESETS keys
 * @param {Document} doc the wizard page's document
 * @param {Date} [now] passed to presetRulesPayload()
 * @returns {{applied: string[], pending: string[], rules: object}}
 *   applied = keys shown in the form; pending = rule keys the current save
 *   path does NOT send from the form (send them from `rules` at save time);
 *   rules = the full presetRulesPayload() body.
 */
export function applyPresetToForm(presetKey, doc, now = new Date()) {
  const preset = getPreset(presetKey);
  const rules = presetRulesPayload(presetKey, now);
  const applied = [];
  const pending = [];
  const byId = (id) => (doc && typeof doc.getElementById === "function" ? doc.getElementById(id) : null);

  for (const [key, field] of Object.entries(GROUP_FORM_FIELDS)) {
    const el = byId(field.id);
    if (!el) continue;
    if (Object.prototype.hasOwnProperty.call(preset.groupFields, key)) {
      if (setInput(doc, el, field.kind, preset.groupFields[key])) applied.push(key);
    } else {
      resetInput(doc, el, field.kind);
    }
  }

  for (const [key, field] of Object.entries(FORM_FIELDS)) {
    if (Object.prototype.hasOwnProperty.call(rules, key)) continue;
    const el = byId(field.id);
    if (el) resetInput(doc, el, field.kind);
  }

  for (const [key, value] of Object.entries(rules)) {
    const field = FORM_FIELDS[key];
    const el = field ? byId(field.id) : null;
    const shown = el ? setInput(doc, el, field.kind, value) : false;
    if (shown) applied.push(key);
    if (!shown || !field.saved) pending.push(key);
  }

  return {applied, pending, rules};
}
