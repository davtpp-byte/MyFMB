"use client";
import { useState } from "react";
import { useRouter } from "next/navigation";
export type CustomerChoice = { id: string; firstName: string; lastName: string; email: string; username: string | null };
export function CustomerSelector({ customers, selected }: { customers: CustomerChoice[]; selected: string }) {
  const router = useRouter();
  const [query, setQuery] = useState("");
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const current = customers.find(c => c.id === selected);
  const matches = customers.filter(c => `${c.firstName} ${c.lastName} ${c.email} ${c.username || ""}`.toLowerCase().includes(query.toLowerCase())).slice(0, 30);
  function choose(id: string) { setOpen(false); setQuery(""); router.push(`/admin?view=customers&customer=${encodeURIComponent(id)}`); }
  return <div className="relative rounded border border-gray-300 bg-white p-4 shadow-panel">
    <label htmlFor="customer-search" className="block text-sm font-bold text-bank-navy">Find a customer</label>
    <p className="mb-2 mt-1 text-xs text-gray-500">Search by name, Username / User ID or email. Select a customer to manage their accounts.</p>
    <div className="flex gap-2">
      <input id="customer-search" role="combobox" aria-expanded={open} aria-controls="customer-options" aria-autocomplete="list" aria-activedescendant={open && matches[active] ? `customer-${matches[active].id}` : undefined} autoComplete="off" placeholder={current ? `${current.firstName} ${current.lastName} · ${current.email}` : "Search customers…"} value={query} onFocus={() => setOpen(true)} onChange={e => { setQuery(e.target.value); setOpen(true); setActive(0); }} onKeyDown={e => {
        if (e.key === "Escape") setOpen(false);
        if (e.key === "ArrowDown") { e.preventDefault(); setOpen(true); setActive(Math.min(active + 1, matches.length - 1)); }
        if (e.key === "ArrowUp") { e.preventDefault(); setActive(Math.max(0, active - 1)); }
        if (e.key === "Enter" && open && matches[active]) { e.preventDefault(); choose(matches[active].id); }
      }} className="w-full rounded border border-gray-300 px-3 py-2.5 text-sm" />
      <button type="button" aria-label="Toggle customer list" onClick={() => setOpen(!open)} className="rounded border px-3 text-bank-navy">▾</button>
    </div>
    {open && <ul id="customer-options" role="listbox" aria-label="Matching customers" className="absolute left-4 right-4 z-20 mt-1 max-h-72 overflow-auto rounded border border-gray-300 bg-white shadow-lg">
      {matches.map((c, i) => <li key={c.id} id={`customer-${c.id}`} role="option" aria-selected={c.id === selected}>
        <button type="button" onMouseEnter={() => setActive(i)} onClick={() => choose(c.id)} className={`w-full border-b px-3 py-3 text-left text-xs ${active === i ? "bg-blue-50" : "hover:bg-gray-50"}`}><strong className="block text-bank-navy">{c.firstName} {c.lastName}</strong><span className="text-gray-500">{c.username ? `${c.username} · ` : ""}{c.email}</span></button>
      </li>)}
      {!matches.length && <li className="p-4 text-xs text-gray-500">No matching customers.</li>}
      {matches.length === 30 && <li className="p-2 text-[10px] text-gray-500">Showing the first 30 matches. Type more to narrow your search.</li>}
    </ul>}
    {current && <p className="mt-3 text-xs text-gray-600">Managing <strong>{current.firstName} {current.lastName}</strong> · {current.email}</p>}
  </div>;
}
