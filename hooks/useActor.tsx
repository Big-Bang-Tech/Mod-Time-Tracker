import React, { createContext, useCallback, useContext, useRef, useState } from 'react';
import { Actor } from '../types';
import ConfirmPasswordModal from '../components/ConfirmPasswordModal';

interface ActorContextValue {
  /** Runs `op` with the cached credentials, prompting for the password when missing or rejected. */
  withActor: <T>(op: (actor: Actor) => Promise<T>) => Promise<T>;
  /** Updates the in-memory password cache (e.g. after a self password change). */
  remember: (password: string) => void;
  username: string;
}

const ActorContext = createContext<ActorContextValue | null>(null);

export const isCancelled = (e: unknown): boolean => e instanceof Error && e.message === 'CANCELLED';

interface ActorProviderProps {
  username: string;
  /** In-memory only (owned by App); must never be persisted. */
  passwordRef: React.MutableRefObject<string | null>;
  children: React.ReactNode;
}

export const ActorProvider: React.FC<ActorProviderProps> = ({ username, passwordRef, children }) => {
  const [prompt, setPrompt] = useState<{ error?: string } | null>(null);
  const resolverRef = useRef<{ resolve: (pw: string) => void; reject: (e: Error) => void } | null>(null);

  const askPassword = (error?: string) =>
    new Promise<string>((resolve, reject) => {
      resolverRef.current = { resolve, reject };
      setPrompt({ error });
    });

  const closePrompt = () => {
    resolverRef.current = null;
    setPrompt(null);
  };

  const withActor = useCallback(async <T,>(op: (actor: Actor) => Promise<T>): Promise<T> => {
    let error: string | undefined;
    for (;;) {
      let password = passwordRef.current;
      if (!password) {
        try {
          password = await askPassword(error);
        } catch (e) {
          closePrompt();
          throw e;
        }
      }
      try {
        const result = await op({ username, password });
        passwordRef.current = password;
        closePrompt();
        return result;
      } catch (e: any) {
        if (typeof e?.message === 'string' && e.message.startsWith('INVALID_CREDENTIALS')) {
          passwordRef.current = null;
          error = 'CONTRASEÑA INCORRECTA.';
          continue;
        }
        closePrompt();
        throw e;
      }
    }
  }, [username, passwordRef]);

  const remember = useCallback((password: string) => { passwordRef.current = password; }, [passwordRef]);

  return (
    <ActorContext.Provider value={{ withActor, remember, username }}>
      {children}
      <ConfirmPasswordModal
        open={prompt !== null}
        error={prompt?.error}
        onSubmit={pw => resolverRef.current?.resolve(pw)}
        onCancel={() => { resolverRef.current?.reject(new Error('CANCELLED')); }}
      />
    </ActorContext.Provider>
  );
};

export const useActor = (): ActorContextValue => {
  const ctx = useContext(ActorContext);
  if (!ctx) throw new Error('useActor must be used within ActorProvider');
  return ctx;
};
