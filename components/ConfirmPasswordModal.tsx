import React, { useState } from 'react';

interface ConfirmPasswordModalProps {
  open: boolean;
  error?: string;
  onSubmit: (password: string) => void;
  onCancel: () => void;
}

const ConfirmPasswordModal: React.FC<ConfirmPasswordModalProps> = ({ open, error, onSubmit, onCancel }) => {
  const [value, setValue] = useState('');
  if (!open) return null;

  const submit = () => {
    if (!value) return;
    onSubmit(value);
    setValue('');
  };

  return (
    <div className="fixed inset-0 bg-mod-dark/95 backdrop-blur-md z-[300] flex items-center justify-center p-4" onClick={onCancel}>
      <div className="bg-mod-card border border-mod-fg/20 w-full max-w-md p-8 space-y-6 shadow-2xl" onClick={e => e.stopPropagation()}>
        <h3 className="text-mod-fg font-black uppercase tracking-[0.3em] text-xs flex items-center gap-2">
          <span className="material-symbols-outlined text-mod-blue">lock</span>
          Confirmar Identidad
        </h3>
        <div>
          <label className="block text-[10px] font-bold text-slate-500 uppercase tracking-widest mb-2">Tu Contraseña</label>
          <input
            autoFocus
            type="password"
            value={value}
            onChange={e => setValue(e.target.value)}
            onKeyDown={e => { if (e.key === 'Enter') submit(); }}
            className="w-full bg-mod-dark border border-mod-border text-mod-fg px-4 py-3 text-sm font-mono focus:border-mod-fg outline-none"
          />
        </div>
        {error && (
          <div className="p-4 border text-[10px] font-bold uppercase tracking-widest bg-red-900/10 border-red-500 text-red-500">{error}</div>
        )}
        <div className="flex gap-3">
          <button onClick={onCancel} className="flex-1 border border-mod-border text-slate-500 py-4 text-[10px] font-bold uppercase tracking-widest hover:text-mod-fg transition-colors">Cancelar</button>
          <button onClick={submit} className="flex-1 bg-mod-fg text-mod-dark font-bold py-4 text-[10px] uppercase tracking-widest hover:bg-mod-blue hover:text-mod-fg transition-all">Confirmar</button>
        </div>
      </div>
    </div>
  );
};

export default ConfirmPasswordModal;
