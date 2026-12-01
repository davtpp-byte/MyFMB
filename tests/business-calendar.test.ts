import { afterEach, describe, expect, it, vi } from "vitest";
import { easternInstant, isBusinessDay, postingWindow, validatePostingDate } from "@/lib/business-calendar";
afterEach(() => vi.unstubAllEnvs());
describe("Eastern business-day policy", () => {
  it("handles weekends, Thanksgiving and Sunday-observed holidays", () => {
    expect(isBusinessDay("2026-11-26")).toBe(false);
    expect(isBusinessDay("2026-11-27")).toBe(true);
    expect(isBusinessDay("2026-11-28")).toBe(false);
    expect(isBusinessDay("2027-07-05")).toBe(false);
    expect(isBusinessDay("2026-02-30")).toBe(false);
    expect(isBusinessDay("2026-07-03")).toBe(true); // Federal Reserve open before Saturday July 4.
  });
  it("converts summer/winter wall-clock times without changing posting hour", () => {
    expect(easternInstant("2026-07-06", "17:00").toISOString()).toBe("2026-07-06T21:00:00.000Z");
    expect(easternInstant("2026-11-25", "17:00").toISOString()).toBe("2026-11-25T22:00:00.000Z");
  });
  it("moves wires past cutoff and skips holidays/weekends", () => {
    expect(postingWindow("WIRE", new Date("2026-11-25T20:59:00Z"))?.earliest).toBe("2026-11-25");
    expect(postingWindow("WIRE", new Date("2026-11-25T21:00:00Z"))?.earliest).toBe("2026-11-27");
    expect(postingWindow("WIRE", new Date("2026-11-27T22:01:00Z"))?.earliest).toBe("2026-11-30");
    expect(postingWindow("INTERNAL")).toBeNull();
  });
  it("applies ACH business-day delay and supports configured cutoff times", () => {
    expect(postingWindow("ACH", new Date("2026-11-25T18:00:00Z"))?.earliest).toBe("2026-11-27");
    expect(postingWindow("ACH", new Date("2026-11-25T19:00:00Z"))?.earliest).toBe("2026-11-30");
    vi.stubEnv("BANK_WIRE_CUTOFF_ET", "13:00");
    expect(postingWindow("WIRE", new Date("2026-11-25T18:30:00Z"))?.earliest).toBe("2026-11-27");
    vi.stubEnv("BANK_WIRE_CUTOFF_ET", "27:00");
    expect(() => postingWindow("WIRE")).toThrow("configuration");
  });
  it("rejects early dates, non-business days, distant dates and unexplained late dates", () => {
    const now = new Date("2026-11-25T18:00:00Z");
    expect(() => validatePostingDate("ACH", "2026-11-25", "", now)).toThrow();
    expect(() => validatePostingDate("ACH", "2026-11-26", "", now)).toThrow();
    expect(() => validatePostingDate("ACH", "2026-12-04", "", now)).toThrow("reason");
    expect(() => validatePostingDate("ACH", "2028-01-03", "Valid later reason", now)).toThrow();
    expect(validatePostingDate("ACH", "2026-12-04", "Requested later posting", now).toISOString()).toBe("2026-12-04T22:00:00.000Z");
  });
});
