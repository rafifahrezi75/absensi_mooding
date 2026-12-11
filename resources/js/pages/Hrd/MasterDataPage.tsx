import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { ArrowLeft, Pencil, Plus, Save, Search, Trash2, RefreshCw } from 'lucide-react';
import { useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';
import { useHrdActive, useHrdBack, useHrdTitle } from '@/layouts/HrdLayout';
import { HrdDetailLayout } from '@/layouts/HrdDetailLayout';
import { Input } from '@/components/ui/input';

type Shift = { id: number; shift_name: string; start_time: string; end_time: string; employees_count: number };
type Entity = { id: number; code: string | null; name: string; employees_count: number };
type MasterKind = 'shifts' | 'entities';
const emptyShift = { shift_name: '', start_time: '08:00', end_time: '17:00' };
const emptyEntity = { code: '', name: '' };
const time = (value: string) => value?.slice(0, 5) || '';
const loadMaster = async () => (await axios.get('/api/hrd/master-data')).data as { shifts: Shift[]; entities: Entity[] };

export function MasterDataPage() {
  const navigate = useNavigate();
  const active = useHrdActive();
  const [params, setParams] = useSearchParams();
  const kind: MasterKind = params.get('tab') === 'entities' ? 'entities' : 'shifts';
  const [data, setData] = useState<{ shifts: Shift[]; entities: Entity[] }>({ shifts: [], entities: [] });
  const [search, setSearch] = useState('');
  const [loading, setLoading] = useState(true);
  const load = async () => {
    setLoading(true);
    try { setData(await loadMaster()); } catch { toast.error('Gagal memuat master data'); } finally { setLoading(false); }
  };
  useEffect(() => { if (active) void load(); }, [active]);
  const open = (id: number | 'new') => navigate(`/hrd/master-data/${kind}/${id}`);
  const term = search.trim().toLowerCase();
  const shifts = data.shifts.filter(row => `${row.shift_name} ${row.start_time} ${row.end_time}`.toLowerCase().includes(term));
  const entities = data.entities.filter(row => `${row.code || ''} ${row.name}`.toLowerCase().includes(term));
  return <div className="mooding-list-page hrd-master-list">
    <div className="hrd-v2-toolbar hrd-v2-master-toolbar">
      <div className="hrd-list-controls">
        <button type="button" className={`hrd-v2-wood ${kind === 'shifts' ? 'hrd-selected' : ''}`} aria-pressed={kind === 'shifts'} onClick={() => setParams({ tab: 'shifts' }, { replace: true })}>Master Shift</button>
        <button type="button" className={`hrd-v2-wood ${kind === 'entities' ? 'hrd-selected' : ''}`} aria-pressed={kind === 'entities'} onClick={() => setParams({ tab: 'entities' }, { replace: true })}>Master Entitas</button>
      </div>
      <div className="hrd-list-controls">
        <div className="hrd-search-field"><Search size={14} /><Input aria-label="Cari master" placeholder={kind === 'shifts' ? 'Cari shift...' : 'Cari entitas...'} value={search} onChange={e => setSearch(e.target.value)} /></div>
        <button type="button" className="hrd-v2-wood" onClick={load} disabled={loading} aria-label="Perbarui data"><RefreshCw size={15} className={loading ? 'animate-spin' : ''} /></button>
        <button type="button" className="hrd-v2-wood" onClick={() => open('new')}><Plus size={15} />Tambah</button>
      </div>
    </div>
    <div className="hrd-table-scroll">
      {kind === 'shifts' ? <table className="hrd-v2-table"><thead><tr><th>Nama Shift</th><th>Jam Masuk</th><th>Jam Pulang</th><th>Karyawan</th><th>Aksi</th></tr></thead><tbody>
        {loading ? <tr><td colSpan={5} className="text-center">Memuat data...</td></tr> : shifts.length === 0 ? <tr><td colSpan={5} className="text-center">Tidak ada data shift</td></tr> : shifts.map(row => <tr key={row.id} onDoubleClick={() => open(row.id)}><td>{row.shift_name}</td><td>{time(row.start_time)}</td><td>{time(row.end_time)}</td><td>{row.employees_count}</td><td><button type="button" className="hrd-v2-wood" onClick={() => open(row.id)}><Pencil size={13} />Detail</button></td></tr>)}
      </tbody></table> : <table className="hrd-v2-table"><thead><tr><th>Kode</th><th>Nama Entitas</th><th>Karyawan</th><th>Aksi</th></tr></thead><tbody>
        {loading ? <tr><td colSpan={4} className="text-center">Memuat data...</td></tr> : entities.length === 0 ? <tr><td colSpan={4} className="text-center">Tidak ada data entitas</td></tr> : entities.map(row => <tr key={row.id} onDoubleClick={() => open(row.id)}><td>{row.code || '-'}</td><td>{row.name}</td><td>{row.employees_count}</td><td><button type="button" className="hrd-v2-wood" onClick={() => open(row.id)}><Pencil size={13} />Detail</button></td></tr>)}
      </tbody></table>}
    </div>
  </div>;
}

export function MasterDataDetailPage() {
  const { kind, id } = useParams<{ kind: string; id: string }>();
  const back = useHrdBack();
  const isEntity = kind === 'entities';
  const isNew = id === 'new';
  const valid = kind === 'entities' || kind === 'shifts';
  const label = isEntity ? 'Entitas' : 'Shift';
  const backUrl = `/hrd/master-data?tab=${isEntity ? 'entities' : 'shifts'}`;
  const [shift, setShift] = useState(emptyShift);
  const [entity, setEntity] = useState(emptyEntity);
  const [original, setOriginal] = useState<Shift | Entity | null>(null);
  const [editing, setEditing] = useState(isNew);
  const [loading, setLoading] = useState(!isNew);
  const [saving, setSaving] = useState(false);
  useHrdTitle(isNew ? `Tambah ${label}` : original ? `${'name' in original ? original.name : original.shift_name} - ${label}` : undefined);
  useEffect(() => {
    let live = true;
    if (!valid || isNew) return;
    loadMaster().then(data => {
      if (!live) return;
      const row = (isEntity ? data.entities : data.shifts).find(item => String(item.id) === id);
      if (!row) { toast.error(`${label} tidak ditemukan`); return; }
      setOriginal(row);
      if ('name' in row) setEntity({ code: row.code || '', name: row.name });
      else setShift({ shift_name: row.shift_name, start_time: time(row.start_time), end_time: time(row.end_time) });
    }).catch(() => { if (live) toast.error(`Gagal memuat ${label}`); }).finally(() => { if (live) setLoading(false); });
    return () => { live = false; };
  }, [kind, id]);
  const save = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!valid || saving || !editing) return;
    setSaving(true);
    try {
      const form = isEntity ? entity : shift;
      const url = `/api/hrd/master-data/${kind}${isNew ? '' : `/${id}`}`;
      await axios({ method: isNew ? 'post' : 'put', url, data: { id: isNew ? 0 : Number(id), ...form } });
      toast.success(`${label} ${isNew ? 'dibuat' : 'diperbarui'}`);
      back(backUrl);
    } catch (error: any) { toast.error(error.response?.data?.message || `Gagal menyimpan ${label}`); } finally { setSaving(false); }
  };
  const remove = async () => {
    if (isNew || !valid || saving || !confirm('Hapus data ini?')) return;
    setSaving(true);
    try { await axios.delete(`/api/hrd/master-data/${kind}/${id}`); toast.success('Data dihapus'); back(backUrl); } catch (error: any) { toast.error(error.response?.data?.message || 'Data tidak dapat dihapus'); } finally { setSaving(false); }
  };
  if (!valid || (!isNew && !loading && !original)) return <div className="hrd-loading"><p>Data tidak ditemukan.</p><button className="hrd-v2-wood" onClick={() => back(backUrl)}>Kembali</button></div>;
  if (loading) return <div className="hrd-loading">Memuat {label}...</div>;
  const formId = `hrd-master-${kind}-${id}`;
  return <HrdDetailLayout title={`Informasi ${label}`} actions={<>
    <button type="button" className="hrd-v2-wood" onClick={() => back(backUrl)}><ArrowLeft size={15} />Kembali</button>
    {!editing && <button type="button" className="hrd-v2-wood" onClick={() => setEditing(true)}><Pencil size={15} />Edit</button>}
    {editing && <button type="submit" form={formId} className="hrd-v2-wood" disabled={saving}><Save size={15} />{saving ? 'Menyimpan...' : 'Simpan'}</button>}
    {!isNew && <button type="button" className="hrd-v2-wood" onClick={remove} disabled={saving}><Trash2 size={15} />Hapus</button>}
  </>} info={<form id={formId} onSubmit={save} className="hrd-master-form">
    {isEntity ? <><label><span>Kode</span><span>:</span><Input disabled={!editing || saving} value={entity.code} onChange={e => setEntity({ ...entity, code: e.target.value })} /></label><label><span>Nama Entitas</span><span>:</span><Input required disabled={!editing || saving} value={entity.name} onChange={e => setEntity({ ...entity, name: e.target.value })} /></label></> : <><label><span>Nama Shift</span><span>:</span><Input required disabled={!editing || saving} value={shift.shift_name} onChange={e => setShift({ ...shift, shift_name: e.target.value })} /></label><label><span>Jam Masuk</span><span>:</span><Input required type="time" disabled={!editing || saving} value={shift.start_time} onChange={e => setShift({ ...shift, start_time: e.target.value })} /></label><label><span>Jam Pulang</span><span>:</span><Input required type="time" disabled={!editing || saving} value={shift.end_time} onChange={e => setShift({ ...shift, end_time: e.target.value })} /></label></>}
  </form>} workspace={<><div className="hrd-v2-workspace-title">DATA PENUGASAN {label.toUpperCase()}</div><div className="hrd-table-scroll"><table className="hrd-v2-table"><thead><tr><th>Nama {label}</th><th>Jumlah Karyawan</th></tr></thead><tbody><tr><td>{(isEntity ? entity.name : shift.shift_name) || '-'}</td><td>{original?.employees_count ?? 0}</td></tr></tbody></table></div></>} />;
}
