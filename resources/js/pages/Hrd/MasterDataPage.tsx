import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Building2, Clock3, Pencil, Plus, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { HrdLayout } from '@/layouts/HrdLayout';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';

type Shift = { id: number; shift_name: string; start_time: string; end_time: string; employees_count: number };
type Entity = { id: number; code: string | null; name: string; employees_count: number };

export function MasterDataPage() {
  const [shifts, setShifts] = useState<Shift[]>([]);
  const [entities, setEntities] = useState<Entity[]>([]);
  const [shiftForm, setShiftForm] = useState({ id: 0, shift_name: '', start_time: '08:00', end_time: '17:00' });
  const [entityForm, setEntityForm] = useState({ id: 0, code: '', name: '' });

  const load = async () => {
    const { data } = await axios.get('/api/hrd/master-data');
    setShifts(data.shifts);
    setEntities(data.entities);
  };

  useEffect(() => { load().catch(() => toast.error('Gagal memuat master data')); }, []);

  const saveShift = async (event: React.FormEvent) => {
    event.preventDefault();
    const url = shiftForm.id ? `/api/hrd/master-data/shifts/${shiftForm.id}` : '/api/hrd/master-data/shifts';
    try {
      await axios({ method: shiftForm.id ? 'put' : 'post', url, data: shiftForm });
      toast.success(shiftForm.id ? 'Shift diperbarui' : 'Shift dibuat');
      setShiftForm({ id: 0, shift_name: '', start_time: '08:00', end_time: '17:00' });
      await load();
    } catch (error: any) { toast.error(error.response?.data?.message || 'Gagal menyimpan shift'); }
  };

  const saveEntity = async (event: React.FormEvent) => {
    event.preventDefault();
    const url = entityForm.id ? `/api/hrd/master-data/entities/${entityForm.id}` : '/api/hrd/master-data/entities';
    try {
      await axios({ method: entityForm.id ? 'put' : 'post', url, data: entityForm });
      toast.success(entityForm.id ? 'Entitas diperbarui' : 'Entitas dibuat');
      setEntityForm({ id: 0, code: '', name: '' });
      await load();
    } catch (error: any) { toast.error(error.response?.data?.message || 'Gagal menyimpan entitas'); }
  };

  const remove = async (kind: 'shifts' | 'entities', id: number) => {
    if (!confirm('Hapus data ini?')) return;
    try {
      await axios.delete(`/api/hrd/master-data/${kind}/${id}`);
      toast.success('Data dihapus');
      await load();
    } catch (error: any) { toast.error(error.response?.data?.message || 'Data tidak dapat dihapus'); }
  };

  return (
    <HrdLayout>
      <div className="mx-auto max-w-6xl space-y-6">
        <div>
          <h1 className="text-xl font-semibold">Master Shift & Entitas</h1>
          <p className="text-sm text-muted-foreground">Atur jam kerja dan kelompok organisasi yang dapat ditugaskan ke karyawan.</p>
        </div>
        <div className="grid gap-6 lg:grid-cols-2">
          <Card>
            <CardHeader><CardTitle className="flex items-center gap-2 text-base"><Clock3 className="h-4 w-4" />Master Shift</CardTitle></CardHeader>
            <CardContent className="space-y-5">
              <form onSubmit={saveShift} className="grid gap-3 sm:grid-cols-2">
                <label className="sm:col-span-2 text-xs font-medium">Nama shift<Input required className="mt-1" value={shiftForm.shift_name} onChange={(e) => setShiftForm({ ...shiftForm, shift_name: e.target.value })} /></label>
                <label className="text-xs font-medium">Jam masuk<Input required type="time" className="mt-1" value={shiftForm.start_time} onChange={(e) => setShiftForm({ ...shiftForm, start_time: e.target.value })} /></label>
                <label className="text-xs font-medium">Jam pulang<Input required type="time" className="mt-1" value={shiftForm.end_time} onChange={(e) => setShiftForm({ ...shiftForm, end_time: e.target.value })} /></label>
                <Button type="submit" size="sm" className="sm:col-span-2 gap-2"><Plus className="h-4 w-4" />{shiftForm.id ? 'Simpan Perubahan' : 'Tambah Shift'}</Button>
              </form>
              <div className="divide-y rounded-md border">
                {shifts.map((shift) => <div key={shift.id} className="flex items-center justify-between gap-3 p-3 text-sm"><div><div className="font-medium">{shift.shift_name}</div><div className="text-xs text-muted-foreground">{shift.start_time.slice(0, 5)}–{shift.end_time.slice(0, 5)} · {shift.employees_count} karyawan</div></div><div className="flex"><Button size="icon" variant="ghost" onClick={() => setShiftForm({ id: shift.id, shift_name: shift.shift_name, start_time: shift.start_time.slice(0, 5), end_time: shift.end_time.slice(0, 5) })}><Pencil className="h-4 w-4" /></Button><Button size="icon" variant="ghost" aria-label="Hapus shift" onClick={() => remove('shifts', shift.id)}><Trash2 className="h-4 w-4 text-destructive" /></Button></div></div>)}
                {shifts.length === 0 && <p className="p-4 text-center text-xs text-muted-foreground">Belum ada shift.</p>}
              </div>
            </CardContent>
          </Card>
          <Card>
            <CardHeader><CardTitle className="flex items-center gap-2 text-base"><Building2 className="h-4 w-4" />Master Entitas</CardTitle></CardHeader>
            <CardContent className="space-y-5">
              <form onSubmit={saveEntity} className="grid gap-3 sm:grid-cols-2">
                <label className="text-xs font-medium">Kode<Input className="mt-1" value={entityForm.code} onChange={(e) => setEntityForm({ ...entityForm, code: e.target.value })} /></label>
                <label className="text-xs font-medium">Nama entitas<Input required className="mt-1" value={entityForm.name} onChange={(e) => setEntityForm({ ...entityForm, name: e.target.value })} /></label>
                <Button type="submit" size="sm" className="sm:col-span-2 gap-2"><Plus className="h-4 w-4" />{entityForm.id ? 'Simpan Perubahan' : 'Tambah Entitas'}</Button>
              </form>
              <div className="divide-y rounded-md border">
                {entities.map((entity) => <div key={entity.id} className="flex items-center justify-between gap-3 p-3 text-sm"><div><div className="font-medium">{entity.name}</div><div className="text-xs text-muted-foreground">{entity.code || 'Tanpa kode'} · {entity.employees_count} karyawan</div></div><div className="flex"><Button size="icon" variant="ghost" onClick={() => setEntityForm({ id: entity.id, code: entity.code || '', name: entity.name })}><Pencil className="h-4 w-4" /></Button><Button size="icon" variant="ghost" aria-label="Hapus entitas" onClick={() => remove('entities', entity.id)}><Trash2 className="h-4 w-4 text-destructive" /></Button></div></div>)}
                {entities.length === 0 && <p className="p-4 text-center text-xs text-muted-foreground">Belum ada entitas.</p>}
              </div>
            </CardContent>
          </Card>
        </div>
      </div>
    </HrdLayout>
  );
}
