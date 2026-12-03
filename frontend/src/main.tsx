import React from 'react';
import ReactDOM from 'react-dom/client';
import App from './App';
import './index.css';

// Apply saved theme & font scale
try {
  const savedTheme = localStorage.getItem('salampos_theme');
  if (savedTheme === 'dark') {
    document.documentElement.classList.add('dark');
  }

  const savedScale = localStorage.getItem('salampos_font_scale');
  if (savedScale === 'sm') {
    document.documentElement.style.fontSize = '14px';
  } else if (savedScale === 'lg') {
    document.documentElement.style.fontSize = '18px';
  }
} catch {
  // ignore
}

// Register Service Worker for Offline PWA Support
if ('serviceWorker' in navigator && window.location.protocol.startsWith('http')) {
  window.addEventListener('load', () => {
    navigator.serviceWorker
      .register('./sw.js')
      .then((reg) => console.log('SalamPOS ServiceWorker registered:', reg.scope))
      .catch((err) => console.warn('SalamPOS ServiceWorker registration failed:', err));
  });
}

ReactDOM.createRoot(document.getElementById('root')!).render(
  <React.StrictMode>
    <App />
  </React.StrictMode>
);
