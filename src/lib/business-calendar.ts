/** Simulation policy, not a promise about any bank or payment network. */
export const BANK_TIME_ZONE = "America/New_York";
export const TIMING: Record<string, { label: string; minDays: number; maxDays: number; cutoff: string; posting: string }> = {
  ACH: { label: "Standard ACH · usually 1–3 business days", minDays: 1, maxDays: 3, cutoff: "14:00", posting: "17:00" },
  WIRE: { label: "Domestic wire · same or next business day", minDays: 0, maxDays: 1, cutoff: "16:00", posting: "17:00" },
  BILL_PAY: { label: "Bill payment · usually 1–3 business days", minDays: 1, maxDays: 3, cutoff: "14:00", posting: "17:00" },
  MOBILE_DEPOSIT: { label: "Mobile deposit · usually 1–3 business days", minDays: 1, maxDays: 3, cutoff: "14:00", posting: "17:00" },
  CARD: { label: "Card purchase · usually 1–3 business days", minDays: 1, maxDays: 3, cutoff: "17:00", posting: "17:30" },
};
export function easternParts(now: Date) {
  const parts = new Intl.DateTimeFormat("en-CA", { timeZone: BANK_TIME_ZONE, year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).formatToParts(now);
  const get = (name: string) => parts.find(p => p.type === name)!.value;
  return { date: `${get("year")}-${get("month")}-${get("day")}`, time: `${get("hour")}:${get("minute")}` };
}
export function addCalendarDays(date: string, count: number) {
  const d = new Date(`${date}T12:00:00Z`); d.setUTCDate(d.getUTCDate() + count); return d.toISOString().slice(0, 10);
}
function weekday(date: string) { return new Date(`${date}T12:00:00Z`).getUTCDay(); }
function nthWeekday(year: number, month: number, day: number, nth: number) {
  const first = `${year}-${String(month).padStart(2, "0")}-01`;
  return addCalendarDays(first, (day - weekday(first) + 7) % 7 + (nth - 1) * 7);
}
export function isBusinessDay(date: string): boolean {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return false;
  const parsed = new Date(`${date}T12:00:00Z`);
  if (!Number.isFinite(parsed.getTime()) || parsed.toISOString().slice(0, 10) !== date || [0, 6].includes(parsed.getUTCDay())) return false;
  const y = parsed.getUTCFullYear();
  const holidays = new Set([
    nthWeekday(y, 1, 1, 3), nthWeekday(y, 2, 1, 3), nthWeekday(y, 9, 1, 1), nthWeekday(y, 10, 1, 2), nthWeekday(y, 11, 4, 4),
  ]);
  let memorial = `${y}-05-31`; while (weekday(memorial) !== 1) memorial = addCalendarDays(memorial, -1); holidays.add(memorial);
  // Federal Reserve calendar: Sunday fixed-date holidays observed Monday;
  // a Saturday holiday does not close the preceding Friday.
  for (const md of ["01-01", "06-19", "07-04", "11-11", "12-25"]) {
    const holiday = `${y}-${md}`; holidays.add(holiday);
    if (weekday(holiday) === 0) holidays.add(addCalendarDays(holiday, 1));
  }
  return !holidays.has(date);
}
export function addBusinessDays(date: string, days: number) {
  let result = date; while (days > 0) { result = addCalendarDays(result, 1); if (isBusinessDay(result)) days--; } return result;
}
export function timingPolicy(method: string | null) {
  const key = method || "ACH";
  if (["INTERNAL", "QUICK_PAY"].includes(key)) return null;
  const base = TIMING[key];
  if (!base) throw new Error("Unsupported payment method");
  const cutoff = process.env[`BANK_${key}_CUTOFF_ET`] || base.cutoff;
  const posting = process.env[`BANK_${key}_POSTING_ET`] || base.posting;
  if (![cutoff, posting].every(t => /^([01]\d|2[0-3]):[0-5]\d$/.test(t)) || posting <= cutoff) throw new Error("Invalid bank timing configuration");
  return { ...base, cutoff, posting };
}
/** Convert an ET wall-clock date/time, including DST, without browser/local TZ assumptions. */
export function easternInstant(date: string, time: string): Date {
  const target = new Date(`${date}T${time}:00Z`).getTime();
  let instant = target;
  for (let i = 0; i < 3; i++) {
    const p = easternParts(new Date(instant));
    instant += target - new Date(`${p.date}T${p.time}:00Z`).getTime();
  }
  return new Date(instant);
}
export function postingWindow(method: string | null, now = new Date()) {
  const policy = timingPolicy(method);
  if (!policy) return null;
  const et = easternParts(now);
  let base = et.date;
  if (!isBusinessDay(base)) { while (!isBusinessDay(base)) base = addCalendarDays(base, 1); }
  else if (et.time >= policy.cutoff) base = addBusinessDays(base, 1);
  return { ...policy, earliest: addBusinessDays(base, policy.minDays), typicalLatest: addBusinessDays(base, policy.maxDays) };
}
export function validatePostingDate(method: string | null, date: string, reason: string, now = new Date()): Date {
  const window = postingWindow(method, now);
  if (!window || !isBusinessDay(date) || date < window.earliest || date > addCalendarDays(easternParts(now).date, 366)) throw new Error("Choose an eligible business day within the next year.");
  if (date > window.typicalLatest && reason.trim().length < 5) throw new Error("A reason of at least five characters is required for a later posting date.");
  if (reason.length > 500) throw new Error("The scheduling reason must be at most 500 characters.");
  const result = easternInstant(date, window.posting);
  if (result <= now) throw new Error("The posting time has passed. Review the refreshed dates.");
  return result;
}
export function formatEastern(date: Date | string) {
  return new Intl.DateTimeFormat("en-US", { timeZone: BANK_TIME_ZONE, weekday: "short", year: "numeric", month: "short", day: "numeric", hour: "numeric", minute: "2-digit", timeZoneName: "short" }).format(new Date(date));
}
