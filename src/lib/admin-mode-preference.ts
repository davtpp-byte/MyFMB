import "server-only";
import { cookies } from "next/headers";
import { isAdminMode, type AdminMode } from "@/lib/admin-mode";
// Per authenticated admin, per browser session. Not a global worker/Telegram flag.
export function adminModeCookieName(adminId: string) { return `fmb_admin_mode_${adminId}`; }
export async function getAdminMode(adminId: string): Promise<AdminMode> {
  const value = (await cookies()).get(adminModeCookieName(adminId))?.value;
  return isAdminMode(value) ? value : "NORMAL";
}
