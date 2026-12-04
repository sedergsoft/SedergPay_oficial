import React from 'react';
import { createRoot } from 'react-dom/client';
import './styles.css';
import './ui-redesign.css';
import './toast.css';
import { App } from './App';
import { PublicPayPage, paymentTokenFromPath } from './PaymentPanel';
import { getInitialLanguage, translate } from './i18n';

const payToken = paymentTokenFromPath();

// Red de seguridad: un fallo inesperado de render no debe dejar la pantalla en
// blanco. Se ofrece recargar en lugar de un lienzo vacío.
class ErrorBoundary extends React.Component<{ children: React.ReactNode }, { failed: boolean }> {
  state = { failed: false };
  static getDerivedStateFromError() { return { failed: true }; }
  componentDidCatch(error: unknown) { console.error('SEDERG_PAY render error', error); }
  render() {
    if (!this.state.failed) return this.props.children;
    const text = (key: string) => translate(getInitialLanguage(), key);
    return <main className="shell narrow">
      <section className="card brand-state" role="alert">
        <h1>{text('app.crashTitle')}</h1>
        <p className="muted">{text('app.crashBody')}</p>
        <button type="button" onClick={() => window.location.reload()}>{text('app.crashReload')}</button>
      </section>
    </main>;
  }
}

createRoot(document.getElementById('root')!).render(
  <React.StrictMode>
    <ErrorBoundary>
      {payToken ? <PublicPayPage token={payToken} /> : <App />}
    </ErrorBoundary>
  </React.StrictMode>,
);
