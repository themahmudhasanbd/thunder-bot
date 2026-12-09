"use client";

import { createContext, useCallback, useContext, useEffect, useState } from "react";
import type { ReactNode } from "react";
import { api, type User } from "./api";

export type LoginResult =
  | { kind: "ok"; user: User }
  | { kind: "2fa"; challenge: string };

interface AuthState {
  user: User | null;
  token: string | null;
  ready: boolean;
  login: (email: string, password: string) => Promise<LoginResult>;
  /** Sign in with Google ID token. */
  loginWithGoogle: (idToken: string) => Promise<LoginResult>;
  /** Complete a 2FA challenge (returned by login) and store the session. */
  verifyTwoFa: (challenge: string, code: string) => Promise<User>;
  /** Refresh the cached user (e.g. after a profile update). */
  setUser: (user: User) => void;
  logout: () => void;
}

const AuthContext = createContext<AuthState | null>(null);

function storeSession(token: string, user: User) {
  try {
    window.localStorage.setItem("tb_token", token);
    window.localStorage.setItem("tb_user", JSON.stringify(user));
  } catch {
    /* storage unavailable — session lives in memory only */
  }
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUserState] = useState<User | null>(null);
  const [token, setToken] = useState<string | null>(null);
  const [ready, setReady] = useState(false);

  useEffect(() => {
    try {
      const t = window.localStorage.getItem("tb_token");
      const u = window.localStorage.getItem("tb_user");
      if (t && u) {
        setToken(t);
        setUserState(JSON.parse(u) as User);
      }
    } catch {
      /* corrupted storage — treat as signed out */
    }
    setReady(true);
  }, []);

  const setUser = useCallback((u: User) => {
    setUserState(u);
    try {
      window.localStorage.setItem("tb_user", JSON.stringify(u));
    } catch {
      /* noop */
    }
  }, []);

  const login = useCallback(async (email: string, password: string): Promise<LoginResult> => {
    const res = await api<{ token?: string; user?: User; requires_2fa?: boolean; challenge?: string }>(
      "/api/login",
      {
        method: "POST",
        body: JSON.stringify({ email, password }),
      }
    );
    if (res.requires_2fa && res.challenge) {
      return { kind: "2fa", challenge: res.challenge };
    }
    if (!res.token || !res.user) {
      throw new Error("The sign-in response was incomplete. Please try again.");
    }
    storeSession(res.token, res.user);
    setToken(res.token);
    setUserState(res.user);
    return { kind: "ok", user: res.user };
  }, []);

  const loginWithGoogle = useCallback(async (idToken: string): Promise<LoginResult> => {
    const res = await api<{ token?: string; user?: User; requires_2fa?: boolean; challenge?: string }>(
      "/api/auth/google",
      {
        method: "POST",
        body: JSON.stringify({ id_token: idToken }),
      }
    );
    if (res.requires_2fa && res.challenge) {
      return { kind: "2fa", challenge: res.challenge };
    }
    if (!res.token || !res.user) {
      throw new Error("The sign-in response was incomplete. Please try again.");
    }
    storeSession(res.token, res.user);
    setToken(res.token);
    setUserState(res.user);
    return { kind: "ok", user: res.user };
  }, []);

  const verifyTwoFa = useCallback(async (challenge: string, code: string): Promise<User> => {
    const res = await api<{ token: string; user: User }>("/api/auth/2fa/verify", {
      method: "POST",
      body: JSON.stringify({ challenge, code: code.trim() }),
    });
    storeSession(res.token, res.user);
    setToken(res.token);
    setUserState(res.user);
    return res.user;
  }, []);

  const logout = useCallback(() => {
    try {
      window.localStorage.removeItem("tb_token");
      window.localStorage.removeItem("tb_user");
    } catch {
      /* noop */
    }
    setToken(null);
    setUserState(null);
    window.location.href = "/login";
  }, []);

  return (
    <AuthContext.Provider value={{ user, token, ready, login, loginWithGoogle, verifyTwoFa, setUser, logout }}>
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth(): AuthState {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error("useAuth must be used within <AuthProvider>");
  return ctx;
}
