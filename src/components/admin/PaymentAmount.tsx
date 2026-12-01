"use client";
import { useState } from "react";
import { formatCents, parseCents } from "@/lib/money";
export function PaymentAmount({ recipients, bulk }: { recipients: number; bulk: boolean }) {
  const [amount, setAmount] = useState("");
  const cents = parseCents(amount);
  return <div>
    <label className="block text-[11px] font-semibold text-gray-700">Amount per recipient<input name="amount" value={amount} onChange={e => setAmount(e.target.value)} inputMode="decimal" placeholder="$0.00" required className="mt-1 block w-full rounded border border-gray-300 bg-white px-3 py-2.5 text-sm" /></label>
    <p className="mt-1 text-[10px] text-gray-500">Minimum $1.00. Maximum per recipient: wire $10,000,000.00; ACH $100,000.00.</p>
    {bulk && <div className="mt-3 rounded border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950"><strong>{recipients} recipients · Total {formatCents(cents && cents > 0 ? cents * recipients : 0)}</strong><label className="mt-2 flex items-start gap-2"><input name="bulkConfirm" value="yes" type="checkbox" required className="mt-0.5" />I reviewed this bulk recipient count and total. Each eligible customer's primary checking account receives the amount above.</label></div>}
  </div>;
}
