"use client";
import { type AdminMode, adminModeLabel } from "@/lib/admin-mode";
import { useState } from "react";
import { useFormStatus } from "react-dom";
import { approveTransactionGroupAction } from "@/lib/admin-actions";
import { easternInstant, formatEastern } from "@/lib/business-calendar";
function Submit({ confirm, scheduled }: { confirm: boolean; scheduled: boolean }) {
  const { pending } = useFormStatus();
  return <button disabled={pending} className="rounded bg-bank-navy px-4 py-2 text-xs font-bold text-white disabled:opacity-50">{pending ? "Applying…" : confirm ? scheduled ? "Confirm scheduled approval" : "Confirm: approve and post now" : scheduled ? "Review posting schedule" : "Approve and post now"}</button>;
}
export function ApprovalControl({ groupKey, window, mode }: { groupKey: string; mode: AdminMode; window: { earliest: string; typicalLatest: string; posting: string; label: string; cutoff: string } | null }) {
  const [date, setDate] = useState(window?.earliest || "");
  const [reason, setReason] = useState("");
  const [confirm, setConfirm] = useState(false);
  return <form action={approveTransactionGroupAction} className="min-w-0 flex-1 space-y-3" onSubmit={e => { if (!confirm) { e.preventDefault(); setConfirm(true); } }}>
    <input type="hidden" name="groupKey" value={groupKey} />
    <input type="hidden" name="approvalMode" value={mode} />
    <p className="text-xs font-bold">{adminModeLabel(mode)} · {window ? "Scheduled posting" : "Immediate on approval"}</p>
    {window && <div className="grid gap-3 rounded border border-gray-200 bg-white p-3 sm:grid-cols-2">
      <label className="text-xs font-semibold text-gray-700">Posting business day · Eastern Time
        <input aria-label="Posting business day" name="postingDate" type="date" min={window.earliest} required value={date} onChange={e => { setDate(e.target.value); setConfirm(false); }} className="mt-1 block w-full rounded border border-gray-300 p-2" />
        <span className="mt-1 block text-[10px] font-normal text-gray-500">{window.label}. Cutoff {window.cutoff} ET; posting {window.posting} ET. Earliest {window.earliest}.</span>
      </label>
      <label className="text-xs font-semibold text-gray-700">Reason for a later date {date > window.typicalLatest ? "(required)" : "(optional)"}
        <input name="scheduleReason" maxLength={500} minLength={date > window.typicalLatest ? 5 : undefined} required={date > window.typicalLatest} value={reason} onChange={e => { setReason(e.target.value); setConfirm(false); }} placeholder="Required beyond the typical timing window" className="mt-1 block w-full rounded border border-gray-300 p-2 font-normal" />
      </label>
    </div>}
    {confirm && <div role="status" className="rounded border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950">
      {window ? <>Approve and schedule posting for <strong>{formatEastern(easternInstant(date, window.posting))}</strong>? Balances stay unchanged until posting.</> : <><strong>Approve and post now?</strong> This changes the displayed account balance immediately.</>}
      {reason && <p className="mt-1">Reason: {reason}</p>}
      <button type="button" onClick={() => setConfirm(false)} className="ml-2 underline">Cancel confirmation</button>
    </div>}
    <Submit confirm={confirm} scheduled={!!window} />
  </form>;
}
