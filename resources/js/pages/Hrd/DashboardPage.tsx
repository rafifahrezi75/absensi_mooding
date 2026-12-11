import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import axios from 'axios';
import { toast } from 'sonner';
import { RefreshCw } from 'lucide-react';

export function DashboardPage() {
  const [data, setData] = useState<any>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [syncing, setSyncing] = useState(false);
  const [location, setLocation] = useState('');

  const refresh = async () => {
    setLoading(true);
    setError('');
    try { setData((await axios.get('/api/hrd/dashboard')).data); }
    catch { setError('Gagal memuat dashboard. Silakan perbarui data.'); }
    finally { setLoading(false); }
  };
  useEffect(() => { void refresh(); }, []);

  const sync = async () => {
    setSyncing(true);
    try {
      const response = await axios.post('/api/hrd/sync-queue');
      toast.success(response.data.message || 'Antrean berhasil disinkronkan');
      await refresh();
    } catch { toast.error('Gagal menyinkronkan antrean'); }
    finally { setSyncing(false); }
  };

  const summary = data?.summary || {};
  const alerts = data?.alerts || {};
  const devices = data?.devices || [];
  const locations = [...new Set<string>(devices.map((device: any) => device.location_name).filter(Boolean))];
  const visibleDevices = devices.filter((device: any) => !location || device.location_name === location);
  const metrics = [
    ['Total Karyawan', summary.total_employees, '#76885D'],
    ['Wajah Terdaftar', summary.enrolled_faces, '#789B84'],
    ['Masuk Hari Ini', summary.today_hadir, '#B58D56'],
    ['Antrean Offline', summary.offline_pending_count, '#B47C69'],
  ] as const;
  const attendance = [
    ['Tepat Waktu', summary.today_tepat_waktu || 0, '#76885D'],
    ['Terlambat', summary.today_terlambat || 0, '#B58D56'],
    ['Jalur PIN', summary.today_fallback_pin || 0, '#B47C69'],
  ] as const;
  const biometric = [
    ['Terdaftar', summary.enrolled_faces || 0, '#789B84'],
    ['Belum Terdaftar', Math.max(0, (summary.total_employees || 0) - (summary.enrolled_faces || 0)), '#B47C69'],
  ] as const;

  return <>
    <div className="mooding-sales-dashboard" aria-busy={loading}>
      <div className="mooding-sales-toolbar">
        <strong>Presensi Hari Ini</strong>
        <span>{new Date().toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta', day: '2-digit', month: 'long', year: 'numeric' })}</span>
        <div className="mooding-sales-tools">
          <button onClick={() => void refresh()} disabled={loading} aria-label="Perbarui dashboard" title="Perbarui dashboard"><RefreshCw size={16} className={loading ? 'animate-spin' : ''} /></button>
          <button onClick={() => void sync()} disabled={syncing || !summary.offline_pending_count}>{syncing ? 'Menyinkronkan…' : 'Sinkron Antrean'}</button>
          <Link to="/hrd/logs">Log & Ekspor</Link>
        </div>
      </div>
      {error && <p className="mooding-load-error" role="alert">{error}</p>}
      {loading && !data ? <p className="p-6" role="status">Memuat dashboard…</p> : data && <>
        <div className="mooding-sales-overview">
          <div className="mooding-sales-charts">
            {[{ title: 'Kehadiran Hari Ini', rows: attendance }, { title: 'Pendaftaran Wajah Karyawan', rows: biometric }].map(({ title, rows }) => {
              const max = Math.max(1, ...rows.map((row) => Number(row[1])));
              return <section className="mooding-sales-panel" key={title}>
                <h2>{title}</h2>
                <div className="mooding-sales-bars">
                  {rows.map(([label, value, color]) => <div key={label} className="mooding-sales-bar-row">
                    <span>{label}</span><div className="mooding-sales-bar-track"><div style={{ width: (Number(value) / max * 100) + '%', backgroundColor: color }} /></div><strong>{value}</strong>
                  </div>)}
                </div>
              </section>;
            })}
          </div>
          <div className="mooding-sales-metrics">
            {metrics.map(([label, value, color]) => <div className="mooding-sales-metric" key={label}><strong style={{ color }}>{value ?? '—'}</strong><span>{label}</span></div>)}
          </div>
        </div>
        <section className="mooding-sales-panel">
          <h2>Perangkat Kiosk</h2>
          <div className="mooding-sales-table-tools"><span>{visibleDevices.length} perangkat</span><select aria-label="Filter lokasi perangkat" value={location} onChange={(event) => setLocation(event.target.value)}><option value="">Semua Lokasi</option>{locations.map((name) => <option key={name}>{name}</option>)}</select></div>
          <div className="overflow-auto"><table className="mooding-sales-table"><thead><tr><th>Nama Perangkat</th><th>Lokasi</th><th>Tipe</th><th>Status</th><th>Terakhir Aktif</th></tr></thead><tbody>
            {visibleDevices.map((device: any) => <tr key={device.id}><td>{device.device_name}</td><td>{device.location_name || '—'}</td><td>{device.location_type || '—'}</td><td>{device.is_online ? 'Online' : 'Standby'}</td><td>{device.last_seen_at ? new Date(device.last_seen_at).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' }) : '—'}</td></tr>)}
            {!visibleDevices.length && <tr><td colSpan={5}>Belum ada perangkat untuk lokasi ini.</td></tr>}
          </tbody></table></div>
        </section>
        <section className="mooding-sales-panel">
          <h2>Audit & Anomali</h2>
          <div className="overflow-auto"><table className="mooding-sales-table"><thead><tr><th>Pemeriksaan</th><th>Jumlah</th><th>Tindak Lanjut</th></tr></thead><tbody>
            {[
              ['Periode Terkunci', alerts.period_locked || 0],
              ['Deviasi Jam Kiosk', alerts.is_time_suspect || 0],
              ['Foto Bukti PIN Belum Diperiksa', alerts.fallback_pin_unverified || 0],
            ].map(([label, value]) => <tr key={label}><td>{label}</td><td>{value}</td><td><Link to="/hrd/logs?anomaly=true">Lihat Log</Link></td></tr>)}
          </tbody></table></div>
        </section>
      </>}
    </div>
  </>;
}
