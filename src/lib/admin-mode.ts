/** Shared labels/types only; no preference or ledger state lives in the browser bundle. */
export const ADMIN_MODES = ["NORMAL", "REAL_LIFE"] as const;
export type AdminMode = typeof ADMIN_MODES[number];
export function isAdminMode(value: unknown): value is AdminMode {
  return value === "NORMAL" || value === "REAL_LIFE";
}
export function adminModeLabel(mode: AdminMode) {
  return mode === "REAL_LIFE" ? "Real-life mode" : "Normal mode";
}
