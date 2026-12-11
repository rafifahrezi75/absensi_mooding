import { useHrdActive } from '@/layouts/HrdLayout';
import React, { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import {
  Search,
  RefreshCw,
  CheckCircle2,
  AlertCircle,
  FileCheck2,
} from 'lucide-react';
import axios from 'axios';
import { toast } from 'sonner';

export function EmployeesPage() {
  const navigate = useNavigate();
  const active = useHrdActive();
  const [employees, setEmployees] = useState<any[]>([]);
  const [loading, setLoading] = useState<boolean>(true);
  const [search, setSearch] = useState<string>('');
  const [filterBio, setFilterBio] = useState<string>('all');
  const [page, setPage] = useState<number>(1);
  const [totalPages, setTotalPages] = useState<number>(1);
  const [syncingMaster, setSyncingMaster] = useState<boolean>(false);

  useEffect(() => {
    if (active) fetchEmployees();
  }, [page, filterBio, active]);

  const fetchEmployees = async () => {
    setLoading(true);
    try {
      const params: any = { page, per_page: 10 };
      if (search) params.search = search;
      if (filterBio !== 'all') params.has_biometric = filterBio;

      const res = await axios.get('/api/hrd/employees', { params });
      setEmployees(res.data.data || []);
      setTotalPages(res.data.last_page || 1);
    } catch {
      toast.error('Gagal mengambil daftar karyawan');
    } finally {
      setLoading(false);
    }
  };

  const handleSearchSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (page === 1) fetchEmployees();
    else setPage(1);
  };

  const handleSyncMaster = async () => {
    setSyncingMaster(true);
    try {
      const res = await axios.post('/api/hrd/sync-master');
      toast.success(res.data.message || 'Master data berhasil disinkronkan');
      fetchEmployees();
    } catch {
      toast.error('Gagal sinkron master data');
    } finally {
      setSyncingMaster(false);
    }
  };

  return (
    <>
      <div className="mooding-list-page mooding-employee-list">
        <form className="hrd-v2-toolbar hrd-v2-right" onSubmit={handleSearchSubmit}>
          <button type="button" className="hrd-v2-wood hrd-v2-icon" onClick={handleSyncMaster} disabled={syncingMaster} title="Sinkron karyawan" aria-label="Sinkron karyawan"><RefreshCw size={20} className={syncingMaster ? 'animate-spin' : ''} /></button>
          <select aria-label="Status wajah" value={filterBio} onChange={event => { setFilterBio(event.target.value); setPage(1); }}><option value="all">Semua Status Wajah</option><option value="yes">Wajah Terdaftar</option><option value="no">Belum Terdaftar</option></select>
          <input type="search" className="hrd-v2-search" aria-label="Cari karyawan" placeholder="Cari nama, ID, jabatan..." value={search} onChange={event => setSearch(event.target.value)} />
          <button type="submit" className="hrd-v2-wood hrd-v2-icon" title="Cari" aria-label="Cari"><Search size={18}/></button>
        </form>
        <div className="hrd-v2-list-content">
            <div className="hrd-v2-table-scroll">
              <table className="hrd-v2-table hrd-v2-employee-table">
                <thead><tr><th>No</th><th>ID Karyawan</th><th>NIK</th><th>Nama Karyawan</th><th>Jabatan</th><th>Shift Kerja</th><th>Status Biometrik</th><th>Persetujuan (UU PDP)</th></tr></thead>
                <tbody>
                  {loading ? <tr><td colSpan={8} className="text-center">Memuat data karyawan...</td></tr> : employees.length === 0 ? <tr><td colSpan={8} className="text-center">Tidak ada data karyawan ditemukan</td></tr> : employees.map((emp, index) => (
                      <tr key={emp.id} className="hrd-v2-click-row" tabIndex={0} onClick={() => navigate(`/hrd/employees/${emp.id}`)} onKeyDown={event => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); navigate(`/hrd/employees/${emp.id}`); } }}>
                        <td>{(page - 1) * 10 + index + 1}</td><td>{emp.id_karyawan || '-'}</td><td>{emp.nomor_induk || '-'}</td><td>{emp.nama_karyawan || '-'}</td><td>{emp.jabatan || '-'}</td>
                        <td className="py-3 px-4">
                          <span className="font-medium">{emp.shift_name}</span>
                        </td>
                        <td className="py-3 px-4">
                          {emp.has_biometric ? (
                            <Badge variant="outline" className="gap-1 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border-emerald-500/20">
                              <CheckCircle2 className="h-3 w-3" />
                              <span>{emp.embeddings_count} Vektor ResNet</span>
                            </Badge>
                          ) : (
                            <Badge variant="outline" className="gap-1 bg-muted text-muted-foreground border-border">
                              <AlertCircle className="h-3 w-3" />
                              <span>Belum Terdaftar</span>
                            </Badge>
                          )}
                        </td>
                        <td className="py-3 px-4 text-muted-foreground">
                          {emp.biometric_consent_at ? (
                            <div className="flex items-center gap-1 font-mono text-[11px] text-emerald-700 dark:text-emerald-300">
                              <FileCheck2 className="h-3.5 w-3.5" />
                              <span>{new Date(emp.biometric_consent_at).toLocaleDateString('id-ID')}</span>
                            </div>
                          ) : (
                            <span className="text-[11px]">-</span>
                          )}
                        </td>
                      </tr>
                    ))}
                </tbody>
              </table>
            </div>

            <div className="hrd-v2-pagination">
              <div>Halaman {page} dari {totalPages}</div>
              <div className="flex gap-2">
                <Button
                  variant="outline"
                  size="sm"
                  disabled={page <= 1}
                  onClick={() => setPage((p) => Math.max(1, p - 1))}
                  className="h-8 text-xs"
                >
                  Sebelumnya
                </Button>
                <Button
                  variant="outline"
                  size="sm"
                  disabled={page >= totalPages}
                  onClick={() => setPage((p) => p + 1)}
                  className="h-8 text-xs"
                >
                  Selanjutnya
                </Button>
              </div>
            </div>
        </div>
      </div>
    </>
  );
}
