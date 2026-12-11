import React, { useEffect, useLayoutEffect, useState, useCallback, createContext, useContext } from 'react';
import { Link, useLocation, useNavigate, useNavigationType } from 'react-router-dom';
import { ChevronDown, LogOut, X } from 'lucide-react';
import type { Location } from 'react-router-dom';
import axios from 'axios';
import './hrd-standard.css';
import { toast } from 'sonner';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';

const navigation = [
  { label: 'Beranda', path: '/hrd/dashboard', color: '#00E676' },
  { label: 'Karyawan', path: '/hrd/employees', color: '#651FFF' },
  { label: 'Shift & Entitas', path: '/hrd/master-data', color: '#FF6D00' },
  { label: 'Log & Audit', path: '/hrd/logs', color: '#FF1744' },
  { label: 'Pengaturan', path: '/hrd/settings', color: '#0B2A6F' },
];

function gemColors(hex: string): React.CSSProperties {
  const rgb = [1, 3, 5].map((offset) => parseInt(hex.slice(offset, offset + 2), 16));
  const mix = (target: number[], weight: number) => 'rgb(' + rgb.map((value, i) => Math.round(value + (target[i] - value) * weight)).join(',') + ')';
  return {
    '--gem-base': hex,
    '--gem-light': mix([248, 241, 232], .26),
    '--gem-rim': mix([248, 241, 232], .46),
    '--gem-shade': mix([30, 20, 15], .24),
    '--gem-dark': mix([30, 20, 15], .55),
  } as React.CSSProperties;
}

type HrdTab = { key: string; location: Location; title: string };
const TabContext = createContext({ active: true, setTitle: (_title: string) => {} });
export function useHrdActive() { return useContext(TabContext).active; }
export function useHrdTitle(title: string | undefined) {
  const { setTitle } = useContext(TabContext);
  useEffect(() => { if (title) setTitle(title); }, [title, setTitle]);
}
const tabKey = (location: Location) => location.pathname.endsWith('/face') ? location.pathname + location.search : location.pathname;
export function useHrdBack() {
  const navigate = useNavigate();
  const location = useLocation();
  return (to: string) => navigate(to, { replace: true, state: { hrdClose: tabKey(location) } });
}
function tabTitle(location: Location) {
  const path = location.pathname;
  const parts = path.split('/');
  if (path.endsWith('/face')) return `Pendaftaran Wajah ${parts[3]}`;
  if (parts[2] === 'employees' && parts[3]) return 'Detail Karyawan';
  if (parts[2] === 'logs' && parts[3]) return `Presensi #${parts[3]}`;
  if (parts[2] === 'master-data' && parts[3]) return `${parts[4] === 'new' ? 'Tambah' : 'Detail'} ${parts[3] === 'entities' ? 'Entitas' : 'Shift'}`;
  return navigation.find(item => item.path === path)?.label || 'HRD';
}
function TabPanel({ tab, active, updateTitle, renderPage }: { tab: HrdTab; active: boolean; updateTitle: (key: string, title: string) => void; renderPage: (location: Location) => React.ReactNode }) {
  const setTitle = useCallback((title: string) => updateTitle(tab.key, title), [tab.key, updateTitle]);
  return <TabContext.Provider value={{ active, setTitle }}>
    <div className="hrd-tab-panel" hidden={!active}>{renderPage(tab.location)}</div>
  </TabContext.Provider>;
}
export function HrdLayout({ renderPage }: { renderPage: (location: Location) => React.ReactNode }) {
  const location = useLocation();
  const navigationType = useNavigationType();
  const navigate = useNavigate();
  const key = tabKey(location);
  const [tabs, setTabs] = useState<HrdTab[]>(() => {
    const parent = navigation.find(item => location.pathname.startsWith(item.path + '/'));
    const initial = { key, location, title: tabTitle(location) };
    if (!parent) return [initial];
    const search = parent.path === '/hrd/master-data' ? `?tab=${location.pathname.split('/')[3] === 'entities' ? 'entities' : 'shifts'}` : '';
    const parentLocation: Location = { ...location, pathname: parent.path, search, hash: '', state: null, key: 'hrd-parent' };
    return [{ key: parent.path, location: parentLocation, title: parent.label }, initial];
  });
  const [currentUser, setCurrentUser] = useState<any>(null);
  const [ready, setReady] = useState(false);
  useEffect(() => {
    let alive = true;
    const token = localStorage.getItem('hrd_token');
    if (token) axios.defaults.headers.common.Authorization = 'Bearer ' + token;
    axios.get('/api/hrd/me').then(({ data }) => { if (alive) { setCurrentUser(data.user); setReady(true); } }).catch(() => { if (alive) navigate('/hrd/login', { replace: true }); });
    return () => { alive = false; };
  }, []);
  useLayoutEffect(() => {
    const closeKey = navigationType !== 'POP' ? (location.state as { hrdClose?: string } | null)?.hrdClose : undefined;
    setTabs(previous => {
      const kept = previous.filter(tab => tab.key !== closeKey || tab.key === key);
      const existing = kept.find(tab => tab.key === key);
      if (existing) return kept.map(tab => tab.key === key ? { ...tab, location } : tab);
      return [...kept, { key, location, title: tabTitle(location) }];
    });
  }, [key, location, navigationType]);
  const updateTitle = useCallback((tabId: string, title: string) => setTabs(previous => previous.map(tab => tab.key === tabId && tab.title !== title ? { ...tab, title } : tab)), []);
  const closeTab = (tab: HrdTab) => {
    if (tab.key !== key) { setTabs(previous => previous.filter(item => item.key !== tab.key)); return; }
    const others = tabs.filter(item => item.key !== tab.key);
    const parent = tab.location.pathname.endsWith('/face') ? tab.location.pathname.replace(/\/face$/, '') : navigation.find(item => tab.location.pathname.startsWith(item.path + '/'))?.path;
    const next = others.find(item => item.key === parent) || others[others.length - 1];
    const fallback = parent || (key === '/hrd/dashboard' ? '/hrd/employees' : '/hrd/dashboard');
    navigate(next ? next.location.pathname + next.location.search : fallback, { replace: true, state: { hrdClose: key } });
  };

  const logout = async () => {
    try { await axios.post('/api/hrd/logout'); } catch {}
    localStorage.removeItem('hrd_token');
    delete axios.defaults.headers.common.Authorization;
    toast.success('Keluar dari panel HRD');
    navigate('/kiosk');
  };

  return (
    <div className="mooding-shell hrd-standard">
      <header className="mooding-topbar mooding-shell-topbar">
        <Link to="/hrd/dashboard" aria-label="Beranda Mooding"><img src="/mooding-ui/mooding-mark.png" className="mooding-brand-mark" alt="Mooding" /></Link>
        <img src="/mooding-ui/mooding-logo.png" className="mooding-brand-logo" alt="Mooding" />
        <DropdownMenu>
          <DropdownMenuTrigger className="mooding-user-menu">
            <span>{currentUser?.name || 'Panel HRD'}</span><span className="mooding-user-avatar">{currentUser?.name?.slice(0, 1) || 'H'}</span><ChevronDown size={16} />
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end"><DropdownMenuItem onClick={logout}><LogOut />Logout</DropdownMenuItem></DropdownMenuContent>
        </DropdownMenu>
      </header>
      <aside className="mooding-sidebar">
        <nav aria-label="Menu utama">
          {navigation.map((item) => (
            <Link key={item.path} to={item.path} aria-label={item.label} aria-current={location.pathname.startsWith(item.path) ? 'page' : undefined} className="mooding-gem-link" style={gemColors(item.color)}>
              <span className="mooding-gem" aria-hidden="true" /><span className="mooding-gem-caption">{item.label}</span>
            </Link>
          ))}
        </nav>
      </aside>
      <main className="mooding-main hrd-v2-main">
        <div className="hrd-tabs hrd-v2-tabbar" role="tablist" aria-label="Tab HRD">
          {tabs.map(tab => <div key={tab.key} className={`hrd-tab ${tab.key === key ? 'is-active' : ''}`}>
            <button type="button" role="tab" aria-selected={tab.key === key} onClick={() => navigate(tab.location.pathname + tab.location.search)}>{tab.title}</button>
            <button type="button" className="hrd-tab-close" aria-label={`Tutup ${tab.title}`} onClick={() => closeTab(tab)}><X size={13} /></button>
          </div>)}
        </div>
        <div className="hrd-tab-area">{ready ? tabs.map(tab => <TabPanel key={tab.key} tab={tab} active={tab.key === key} updateTitle={updateTitle} renderPage={renderPage} />) : <div className="hrd-loading">Memuat panel HRD...</div>}</div>
      </main>
    </div>
  );
}
