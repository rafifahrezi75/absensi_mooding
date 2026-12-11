import React, { useState } from 'react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
export function HrdDetailLayout({ actions, info, workspace, title = 'Informasi' }: { actions: React.ReactNode; info: React.ReactNode; workspace: React.ReactNode; title?: string }) {
  const [open, setOpen] = useState(true);
  return <div className={`hrd-v2-detail ${open ? '' : 'is-collapsed'}`}>
    {open && <aside className="hrd-v2-detail-left">
      <div className="hrd-v2-actionbar"><div className="hrd-v2-action-items">{actions}</div><button type="button" className="hrd-v2-collapse" title="Tutup panel informasi" aria-label="Tutup panel informasi" onClick={() => setOpen(false)}><ChevronLeft size={21} fill="currentColor"/></button></div>
      <section className="hrd-v2-info" aria-label={title}>{info}</section>
    </aside>}
    <section className="hrd-v2-workspace">
      {!open && <button type="button" className="hrd-v2-collapse hrd-v2-open" title="Buka panel informasi" aria-label="Buka panel informasi" onClick={() => setOpen(true)}><ChevronRight size={21} fill="currentColor"/></button>}
      <div className="hrd-v2-workspace-body">{workspace}</div>
    </section>
  </div>;
}
