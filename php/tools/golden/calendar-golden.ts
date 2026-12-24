/*
 * Generates php/tests/fixtures/calendar-golden.json from the ORIGINAL TypeScript calendar.
 * Run from the repository root:  npx tsx php/tools/golden/calendar-golden.ts > php/tests/fixtures/calendar-golden.json
 * The PHP port is tested against this file (tests/Unit/BusinessCalendarGoldenTest.php).
 */
import { isBusinessDay, postingWindow, validatePostingDate, easternInstant, addCalendarDays } from "../../../src/lib/business-calendar";

const methods = ["ACH", "WIRE", "CARD"];
const times = ["09:00", "13:59", "14:00", "15:59", "16:00", "17:00", "23:30"];
const rows: unknown[] = [];
let day = "2026-01-01";
for (let i = 0; i < 365; i++, day = addCalendarDays(day, 1)) {
  rows.push(["day", day, isBusinessDay(day) ? 1 : 0]);
  for (const time of times) {
    for (const method of methods) {
      const now = easternInstant(day, time);
      const w = postingWindow(method, now)!;
      let posting: string | null = null;
      try {
        posting = validatePostingDate(method, w.earliest, "", now).toISOString();
      } catch (e) {
        posting = "ERR";
      }
      rows.push(["win", day, time, method, w.earliest, w.typicalLatest, posting]);
    }
  }
}
process.stdout.write(JSON.stringify(rows));
