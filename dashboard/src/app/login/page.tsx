"use client";

import { useEffect, useRef, useState } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import { AlertCircle, Eye, EyeOff, ShieldCheck } from "lucide-react";
import { useAuth } from "@/lib/auth";
import { friendlyError } from "@/lib/api";
import { Button } from "@/components/ui/Button";
import { Field, Input } from "@/components/ui/Field";
import { Spinner } from "@/components/ui/Spinner";
import { AuthShell } from "@/components/AuthShell";

declare global {
  interface Window {
    google?: {
      accounts?: {
        id?: {
          initialize: (config: { client_id: string; callback: (response: { credential?: string }) => void }) => void;
          renderButton: (element: HTMLElement, options: Record<string, unknown>) => void;
        };
      };
    };
  }
}

export default function LoginPage() {
  const { user, ready, login, loginWithGoogle, verifyTwoFa } = useAuth();
  const router = useRouter();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  // 2FA step state
  const [challenge, setChallenge] = useState<string | null>(null);
  const [code, setCode] = useState("");
  const [googleLoading, setGoogleLoading] = useState(false);
  const googleBtnRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (ready && user) {
      router.replace(user.role === "admin" ? "/admin" : "/client");
    }
  }, [ready, user, router]);

  // Google Identity Services
  useEffect(() => {
    if (!ready || user || challenge !== null) return;
    const clientId = process.env.NEXT_PUBLIC_GOOGLE_CLIENT_ID;
    if (!clientId || !googleBtnRef.current) return;

    const handleCredential = async (response: { credential?: string }) => {
      if (!response.credential) return;
      setError(null);
      setGoogleLoading(true);
      try {
        const res = await loginWithGoogle(response.credential);
        if (res.kind === "2fa") {
          setChallenge(res.challenge);
          setCode("");
        } else {
          go(res.user);
        }
      } catch (err) {
        setError(friendlyError(err));
      } finally {
        setGoogleLoading(false);
      }
    };

    const renderButton = () => {
      if (!window.google?.accounts?.id || !googleBtnRef.current) return;
      googleBtnRef.current.innerHTML = "";
      window.google.accounts.id.initialize({
        client_id: clientId,
        callback: handleCredential,
      });
      window.google.accounts.id.renderButton(googleBtnRef.current, {
        theme: "outline",
        size: "large",
        width: googleBtnRef.current.offsetWidth || 320,
        text: "signin_with",
      });
    };

    if (document.getElementById("google-identity-script")) {
      renderButton();
      return;
    }
    const script = document.createElement("script");
    script.id = "google-identity-script";
    script.src = "https://accounts.google.com/gsi/client";
    script.async = true;
    script.defer = true;
    script.onload = renderButton;
    document.head.appendChild(script);
  }, [ready, user, challenge, loginWithGoogle, router]);

  const go = (u: { role: string }) => router.push(u.role === "admin" ? "/admin" : "/client");

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      const res = await login(email.trim(), password);
      if (res.kind === "2fa") {
        setChallenge(res.challenge);
        setCode("");
      } else {
        go(res.user);
      }
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSubmitting(false);
    }
  };

  const submitCode = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!challenge) return;
    setError(null);
    setSubmitting(true);
    try {
      const u = await verifyTwoFa(challenge, code);
      go(u);
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSubmitting(false);
    }
  };

  if (!ready) {
    return (
      <div className="flex min-h-screen items-center justify-center">
        <Spinner />
      </div>
    );
  }
  if (user) return null;

  return (
    <AuthShell
      title={challenge === null ? "Welcome back" : "Check your authenticator"}
      subtitle={
        challenge === null
          ? "Sign in to your Thunder Bot dashboard."
          : "Enter the 6-digit code from your authenticator app."
      }
    >
      {error && (
        <div
          className="mb-5 flex items-start gap-2.5 rounded-xl bg-red-50 p-3.5 text-sm text-red-700 ring-1 ring-inset ring-red-200"
          role="alert"
        >
          <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden />
          {error}
        </div>
      )}

      {challenge === null ? (
        <>
        <form onSubmit={submit} className="space-y-4">
          <Field label="Email address">
            <Input
              type="email"
              autoComplete="email"
              required
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              placeholder="you@company.com"
            />
          </Field>
          <div>
            <Field label="Password">
              <div className="relative">
                <Input
                  type={showPassword ? "text" : "password"}
                  autoComplete="current-password"
                  required
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  placeholder="••••••••"
                  className="pr-11"
                />
                <button
                  type="button"
                  onClick={() => setShowPassword((v) => !v)}
                  aria-label={showPassword ? "Hide password" : "Show password"}
                  className="absolute inset-y-0 right-0 flex w-11 items-center justify-center rounded-r-lg text-slate-400 transition-colors hover:text-slate-700"
                >
                  {showPassword ? <EyeOff className="h-4.5 w-4.5" /> : <Eye className="h-4.5 w-4.5" />}
                </button>
              </div>
            </Field>
            <div className="mt-2 text-right">
              <Link
                href="/forgot-password"
                className="text-sm font-medium text-brand-700 hover:text-brand-800"
              >
                Forgot password?
              </Link>
            </div>
          </div>
          <Button type="submit" loading={submitting} className="w-full !py-3">
            Sign in
          </Button>
        </form>

        {process.env.NEXT_PUBLIC_GOOGLE_CLIENT_ID && (
          <>
            <div className="my-5 flex items-center gap-3">
              <div className="h-px flex-1 bg-slate-200" />
              <span className="text-xs font-medium text-slate-500">or</span>
              <div className="h-px flex-1 bg-slate-200" />
            </div>
            <div ref={googleBtnRef} className="flex justify-center" />
            {googleLoading && (
              <p className="mt-2 text-center text-xs text-slate-500">Signing in with Google…</p>
            )}
          </>
        )}
        </>
      ) : (
        <form onSubmit={submitCode} className="space-y-4">
          <div className="flex items-center gap-2.5 rounded-xl bg-brand-50 px-4 py-3 ring-1 ring-inset ring-brand-100">
            <ShieldCheck className="h-5 w-5 shrink-0 text-brand-700" aria-hidden />
            <p className="text-xs leading-relaxed text-brand-900">
              Two-factor authentication is on for this account. A backup code works here too.
            </p>
          </div>
          <Field label="Authentication code">
            <Input
              inputMode="numeric"
              autoComplete="one-time-code"
              required
              value={code}
              onChange={(e) => setCode(e.target.value)}
              placeholder="123456"
              className="text-center font-mono text-lg tracking-[0.3em]"
              autoFocus
            />
          </Field>
          <Button type="submit" loading={submitting} className="w-full !py-3">
            Verify & sign in
          </Button>
          <div className="text-center">
            <button
              type="button"
              onClick={() => {
                setChallenge(null);
                setCode("");
                setError(null);
              }}
              className="text-sm font-medium text-slate-500 transition-colors hover:text-brand-700"
            >
              ← Back to sign in
            </button>
          </div>
        </form>
      )}
    </AuthShell>
  );
}
