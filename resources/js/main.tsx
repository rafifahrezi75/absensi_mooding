import React, { StrictMode } from 'react';
import ReactDOM from 'react-dom/client';
import type { Root } from 'react-dom/client';
import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom';
import { ThemeProvider } from '@/context/theme-provider';
import { Toaster } from 'sonner';

import { KioskPage } from '@/pages/Kiosk/KioskPage';
function AppRoutes() {
  return <Routes>
    <Route path="/" element={<Navigate to="/kiosk" replace />} />
    <Route path="/kiosk" element={<KioskPage />} />
    <Route path="/machine" element={<KioskPage machineMode />} />
    <Route path="*" element={<Navigate to="/kiosk" replace />} />
  </Routes>;
}

function App() {
  return (
    <ThemeProvider defaultTheme="light" storageKey="kiosk-theme">
      <BrowserRouter>
        <AppRoutes />
      </BrowserRouter>
      <Toaster position="top-right" richColors closeButton />
    </ThemeProvider>
  );
}

const rootElement = document.getElementById('root');
if (rootElement) {
  const rootWithInstance = rootElement as HTMLElement & { reactRoot?: Root };
  const reactRoot = rootWithInstance.reactRoot ?? ReactDOM.createRoot(rootElement);
  rootWithInstance.reactRoot = reactRoot;

  reactRoot.render(
    <StrictMode>
      <App />
    </StrictMode>
  );
}
