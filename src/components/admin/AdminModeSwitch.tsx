"use client";
import { useFormStatus } from "react-dom";
import { switchAdminMode } from "@/lib/admin-mode-actions";
import { type AdminMode } from "@/lib/admin-mode";
function Toggle({ mode }: { mode: AdminMode }) {
  const { pending } = useFormStatus();
  return <div role="group" aria-label="Admin experience" className="flex flex-wrap gap-2">
    <button type="submit" name="mode" value="NORMAL" disabled={pending} aria-pressed={mode === "NORMAL"} className={`rounded border-2 px-4 py-2 text-sm font-bold disabled:opacity-50 ${mode === "NORMAL" ? "border-bank-navy bg-bank-navy text-white" : "border-gray-400 bg-white text-bank-navy"}`}>Normal mode</button>
    <button type="submit" name="mode" value="REAL_LIFE" disabled={pending} aria-pressed={mode === "REAL_LIFE"} className={`rounded border-2 px-4 py-2 text-sm font-bold disabled:opacity-50 ${mode === "REAL_LIFE" ? "border-teal-900 bg-teal-900 text-white" : "border-teal-700 bg-white text-teal-900"}`}>Real-life mode</button>
    {pending && <span role="status" className="self-center text-xs">Switching experience…</span>}
  </div>;
}
export function AdminModeSwitch({ mode, context }: { mode: AdminMode; context: Record<string, string | undefined> }) {
  const real = mode === "REAL_LIFE";
  return <section aria-label="Current approval mode" className={`rounded-lg border-2 p-4 sm:p-5 ${real ? "border-teal-700 bg-teal-100" : "border-gray-300 bg-white"}`}>
    <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
      <h2 className={`text-base font-bold ${real ? "text-teal-950" : "text-bank-navy"}`}>{real ? "Real-life mode · Scheduled customer payments" : "Normal mode · Immediate posting on approval"}</h2>
      <span className="rounded border bg-white px-2 py-1 text-[10px] font-bold uppercase text-gray-600">Your browser session only</span>
    </div>
    <form action={switchAdminMode}>{Object.entries(context).map(([key, value]) => value ? <input key={key} type="hidden" name={key} value={value} /> : null)}<Toggle mode={mode} /></form>
    <p className="mt-3 text-xs leading-relaxed text-gray-700">{real ? "Customer payments follow the posting date you approve, with Eastern-time cutoffs and business days." : "New payment approvals post immediately. No posting-date selection is required."} Direct admin payments and non-payment approvals take effect immediately in both modes.</p>
    <p className="mt-1 text-xs font-semibold text-gray-700">Switching never changes an existing scheduled payment. Both modes use the same accounts and receive Telegram notifications; Telegram asks for its own explicit approval mode.</p>
  </section>;
}
