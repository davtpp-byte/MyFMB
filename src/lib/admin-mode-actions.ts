"use server";
import { cookies } from "next/headers";
import { redirect } from "next/navigation";
import { requireAdmin } from "@/lib/auth";
import { isAdminMode } from "@/lib/admin-mode";
import { adminModeCookieName } from "@/lib/admin-mode-preference";
export async function switchAdminMode(formData: FormData) {
  const admin = await requireAdmin();
  const mode = formData.get("mode");
  if (!isAdminMode(mode)) throw new Error("Invalid admin mode");
  (await cookies()).set(adminModeCookieName(admin.id), mode, {
    httpOnly: true, sameSite: "lax", secure: process.env.NODE_ENV === "production", path: "/",
  });
  // Allow only known query fields; never accept an arbitrary redirect target.
  const params = new URLSearchParams();
  for (const key of ["view", "customer", "account", "filter"]) {
    const value = formData.get(key);
    if (typeof value === "string" && value.length <= 100 && /^[a-zA-Z0-9_-]+$/.test(value)) params.set(key, value);
  }
  redirect(`/admin${params.size ? `?${params}` : ""}`);
}
