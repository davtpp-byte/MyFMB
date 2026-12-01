"use client";
import { useActionState } from "react";
import { simulateTelegramAction } from "@/lib/workflow-test-actions";
import type { TelegramMessage } from "@/lib/telegram";
export function TelegramSandbox({ message }: { message: TelegramMessage }) {
  const [reply, action, busy] = useActionState(simulateTelegramAction, null);
  const current = reply || message;
  return <div className="rounded-xl border border-blue-200 bg-blue-50 p-4 text-xs">
    <p className="mb-2 text-[10px] font-bold uppercase tracking-wide text-blue-800">Local Telegram simulator · no message sent</p>
    <p className="whitespace-pre-line leading-relaxed text-gray-800" aria-live="polite">{current.text}</p>
    <div className="mt-3 space-y-2">{current.buttons.map((row, i) => <div key={i} className="flex flex-wrap gap-2">{row.map((b, j) => b.callback_data ? <form key={j} action={action}><input type="hidden" name="token" value={b.callback_data} /><button disabled={busy} className="rounded border border-blue-300 bg-white px-3 py-2 font-semibold text-blue-900 disabled:opacity-50">{b.text}</button></form> : <a key={j} href={b.url ? `${new URL(b.url).pathname}${new URL(b.url).search}` : "/admin"} className="rounded border border-blue-300 bg-white px-3 py-2 font-semibold text-blue-900">{b.text}</a>)}</div>)}</div>
  </div>;
}
