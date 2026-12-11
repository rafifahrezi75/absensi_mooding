import React, { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { Lock, Wifi, WifiOff, Clock, Shield, Moon, Sun, RefreshCw } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Badge } from '@/components/ui/badge';
import { useTheme } from '@/context/theme-provider';
import { getOfflineQueueCount, syncOfflineQueue } from '@/lib/offlineQueue';
import axios from 'axios';
import { toast } from 'sonner';

interface KioskLayoutProps {
  children: React.ReactNode;
  locationInfo?: any;
  machineMode?: boolean;
  onOpenHrdModal?: () => void;
  onCloseHrdModal?: () => void;
}

export function KioskLayout({
  children,
  locationInfo,
  machineMode = false,
  onOpenHrdModal,
  onCloseHrdModal,
}: KioskLayoutProps) {
  const navigate = useNavigate();
  const { theme, setTheme } = useTheme();

  const [currentTime, setCurrentTime] = useState<string>('');
  const [currentDate, setCurrentDate] = useState<string>('');
  const [isOnline, setIsOnline] = useState<boolean>(navigator.onLine);
  const [queueCount, setQueueCount] = useState<number>(0);
  const [isPinModalOpen, setIsPinModalOpen] = useState<boolean>(false);
  const [hrdPin, setHrdPin] = useState<string>('');
  const [pinError, setPinError] = useState<string>('');
  const [isVerifying, setIsVerifying] = useState<boolean>(false);
  const [isSyncing, setIsSyncing] = useState<boolean>(false);

  useEffect(() => {
    const updateTime = () => {
      const now = new Date();
      setCurrentTime(
        now.toLocaleTimeString('id-ID', {
          hour: '2-digit',
          minute: '2-digit',
          second: '2-digit',
          hour12: false,
          timeZone: 'Asia/Jakarta',
        })
      );
      setCurrentDate(
        now.toLocaleDateString('id-ID', {
          weekday: 'long',
          year: 'numeric',
          month: 'long',
          day: 'numeric',
          timeZone: 'Asia/Jakarta',
        })
      );
    };

    updateTime();
    const timer = setInterval(updateTime, 1000);
    return () => clearInterval(timer);
  }, []);

  useEffect(() => {
    const handleOnline = () => {
      setIsOnline(true);
      toast.success('Koneksi terhubung kembali');
      triggerSync();
    };

    const handleOffline = () => {
      setIsOnline(false);
      toast.warning('Mode Offline aktif — data absensi disimpan lokal');
    };

    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);

    const checkQueue = async () => {
      try {
        const count = await getOfflineQueueCount();
        setQueueCount(count);
      } catch (e) {}
    };

    checkQueue();
    const queueInterval = setInterval(checkQueue, 4000);

    return () => {
      window.removeEventListener('online', handleOnline);
      window.removeEventListener('offline', handleOffline);
      clearInterval(queueInterval);
    };
  }, []);

  const triggerSync = async () => {
    if (!navigator.onLine || isSyncing) return;
    setIsSyncing(true);
    try {
      const res = await syncOfflineQueue();
      if (res.synced > 0) {
        toast.success(`${res.synced} data tersimpan offline berhasil disinkronkan`);
      }
      const count = await getOfflineQueueCount();
      setQueueCount(count);
    } catch (err) {
    } finally {
      setIsSyncing(false);
    }
  };

  const openHrdPinModal = () => {
    onOpenHrdModal?.();
    setIsPinModalOpen(true);
  };

  const closeHrdPinModal = () => {
    setIsPinModalOpen(false);
    setHrdPin('');
    setPinError('');
    onCloseHrdModal?.();
  };

  const handleVerifyPin = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!hrdPin) return;

    setIsVerifying(true);
    setPinError('');

    try {
      const res = await axios.post('/api/kiosk/auth-verify', { pin: hrdPin });
      if (res.data.success) {
        localStorage.setItem('hrd_token', res.data.token);
        localStorage.setItem('hrd_session_user', JSON.stringify(res.data.user));
        axios.defaults.headers.common['Authorization'] = `Bearer ${res.data.token}`;
        toast.success('Kunci Kiosk terbuka');
        setIsPinModalOpen(false);
        setHrdPin('');
        onOpenHrdModal?.();
        navigate('/hrd/dashboard');
      }
    } catch (err: any) {
      setPinError(err.response?.data?.message || 'PIN HRD tidak sesuai');
    } finally {
      setIsVerifying(false);
    }
  };

  return (
    <div className={`mooding-kiosk-shell ${machineMode ? 'mooding-machine-shell' : ''} flex min-h-screen select-none flex-col text-foreground`}>
      <header className="mooding-topbar sticky top-0 z-30 flex h-14 items-center justify-between px-3 shadow-md">
        <div className="flex items-center gap-3">
          <button
            type="button"
            onClick={openHrdPinModal}
            className="flex items-center gap-2.5 px-2 py-1 text-left text-white transition-colors hover:bg-white/10 focus:outline-none"
            title="Klik untuk membuka panel HRD"
          >
            <img src="/mooding-ui/mooding-mark.png" className="h-9 w-10 object-contain" alt="Mooding" />
            <div>
              <div className="text-sm font-semibold tracking-tight">
                {locationInfo?.location_name || 'Terminal Kiosk Absensi'}
              </div>
              <div className="flex items-center gap-1.5 text-xs text-white/75">
                <span>{locationInfo?.kota || 'Cabang Utama'}</span>
                <span>•</span>
                <span className="capitalize">{locationInfo?.location_type || 'Kiosk'}</span>
              </div>
            </div>
          </button>
        </div>

        <img src="/mooding-ui/mooding-logo.png" className="pointer-events-none absolute left-1/2 h-12 max-w-40 -translate-x-1/2 object-contain" alt="Mooding" />

        <div className="flex items-center gap-4">
          <div className="hidden sm:flex flex-col items-end">
            <div className="flex items-center gap-1.5 font-mono text-base font-bold tabular-nums text-white">
              <Clock className="h-4 w-4 text-[#f4df68]" />
              <span>{currentTime} WIB</span>
            </div>
            <div className="text-xs text-white/70">{currentDate}</div>
          </div>

          <div className="flex items-center gap-2">
            {isOnline ? (
              <Badge variant="outline" className="gap-1 border-emerald-500/30 bg-emerald-500/10 text-emerald-600 dark:text-emerald-400">
                <Wifi className="h-3 w-3" />
                <span>Online</span>
              </Badge>
            ) : (
              <Badge variant="destructive" className="gap-1">
                <WifiOff className="h-3 w-3" />
                <span>Offline</span>
              </Badge>
            )}

            {queueCount > 0 && (
              <button
                onClick={triggerSync}
                disabled={isSyncing || !isOnline}
                className="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-medium rounded-full bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/30 hover:bg-amber-500/25 transition-colors"
                title="Klik untuk sinkronisasi antrean"
              >
                <RefreshCw className={`h-3 w-3 ${isSyncing ? 'animate-spin' : ''}`} />
                <span>{queueCount} Antrean</span>
              </button>
            )}

            <Button
              data-machine-hidden={machineMode ? 'true' : undefined}
              variant="ghost"
              size="icon"
              className="h-8 w-8 rounded-full"
              onClick={() => setTheme(theme === 'dark' ? 'light' : 'dark')}
              title="Ganti Tema"
            >
              {theme === 'dark' ? <Sun className="h-4 w-4" /> : <Moon className="h-4 w-4" />}
            </Button>

            <Button
              data-machine-hidden={machineMode ? 'true' : undefined}
              variant="outline"
              size="sm"
              className="gap-1.5 text-xs font-medium h-8"
              onClick={openHrdPinModal}
            >
              <Lock className="h-3.5 w-3.5" />
              <span className="hidden md:inline">Panel HRD</span>
            </Button>
          </div>
        </div>
      </header>

      <main className="m-1 flex flex-1 flex-col border border-[#7c310d] bg-[#eef0f5] shadow-inner">{children}</main>

      <Dialog open={isPinModalOpen} onOpenChange={closeHrdPinModal}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <Lock className="h-5 w-5 text-primary" />
              <span>Buka Kunci Panel HRD</span>
            </DialogTitle>
            <DialogDescription>
              Masukkan PIN Admin atau HRD untuk mengakses pengaturan perangkat dan data biometrik.
            </DialogDescription>
          </DialogHeader>

          <form onSubmit={handleVerifyPin} className="space-y-4 pt-2">
            <div className="space-y-2">
              <Input
                type="password"
                maxLength={8}
                placeholder="Masukkan 6-digit PIN"
                value={hrdPin}
                onChange={(e) => setHrdPin(e.target.value)}
                className="text-center text-2xl tracking-widest font-mono h-12"
                autoFocus
              />
              {pinError && <div className="text-xs text-destructive text-center font-medium">{pinError}</div>}
            </div>

            <div className="grid grid-cols-3 gap-2 pt-1">
              {['1', '2', '3', '4', '5', '6', '7', '8', '9', 'C', '0', '⌫'].map((k) => (
                <Button
                  key={k}
                  type="button"
                  variant="outline"
                  className="h-11 text-base font-semibold"
                  onClick={() => {
                    if (k === 'C') setHrdPin('');
                    else if (k === '⌫') setHrdPin((prev) => prev.slice(0, -1));
                    else if (hrdPin.length < 8) setHrdPin((prev) => prev + k);
                  }}
                >
                  {k}
                </Button>
              ))}
            </div>

            <div className="flex gap-2 pt-2">
              <Button
                type="button"
                variant="ghost"
                className="w-1/2"
                onClick={closeHrdPinModal}
              >
                Batal
              </Button>
              <Button type="submit" className="w-1/2" disabled={isVerifying || hrdPin.length < 4}>
                {isVerifying ? 'Memeriksa...' : 'Buka Kunci'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
