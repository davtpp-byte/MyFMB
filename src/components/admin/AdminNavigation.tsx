"use client";
import { useRouter } from "next/navigation";
export function AdminNavigation({ sections, view, customerId }: { sections: { id: string; label: string }[]; view: string; customerId: string }) {
  const router = useRouter();
  const href = (id: string) => `?view=${id}${customerId ? `&customer=${encodeURIComponent(customerId)}` : ""}`;
  return <nav aria-label="Admin sections" className="sticky top-0 z-10 rounded border border-gray-300 bg-white p-2 shadow-panel">
    <label className="block text-xs font-bold text-bank-navy md:hidden">Admin section<select aria-label="Admin section" value={view} onChange={e => router.push(href(e.target.value))} className="mt-1 block w-full rounded border p-2">{sections.map(s => <option key={s.id} value={s.id}>{s.label}</option>)}</select></label>
    <div className="hidden flex-wrap gap-1 md:flex">{sections.map(s => <a key={s.id} aria-current={view === s.id ? "page" : undefined} href={href(s.id)} className={`rounded px-3 py-2 text-xs font-semibold ${view === s.id ? "bg-bank-navy text-white" : "text-bank-navy hover:bg-bank-sand"}`}>{s.label}</a>)}</div>
  </nav>;
}
