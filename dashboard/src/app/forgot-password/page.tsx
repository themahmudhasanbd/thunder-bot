"use client";

import { useState } from "react";
import Link from "next/link";
import { AlertCircle, CheckCircle2, MailOpen } from "lucide-react";
import { api, friendlyError } from "@/lib/api";
import { Button } from "@/components/ui/Button";
import { Field, Input } from "@/components/ui/Field";
import { AuthShell } from "@/components/AuthShell";

export default function ForgotPasswordPage() {
  const [email, setEmail] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [sent, setSent] = useState(false);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      await api("/api/auth/forgot-password", {
        method: "POST",
        body: JSON.stringify({ email: email.trim() }),
      });
      setSent(true);
    } catch (err) {
      setError(friendlyError(err));
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <AuthShell
      title={sent ? "Check your email" : "Forgot password?"}
      subtitle={
        sent
          ? "We sent a reset link if that email has an account."
          : "Enter your account email and we'll send you a reset link."
      }
    >
      {sent ? (
        <div>
          <div className="flex items-center gap-3 rounded-xl bg-emerald-50 px-4 py-3.5 ring-1 ring-inset ring-emerald-200">
            <CheckCircle2 className="h-5 w-5 shrink-0 text-emerald-600" aria-hidden />
            <p className="text-sm leading-relaxed text-emerald-900">
              If an account exists for{" "}
              <span className="font-semibold">{email.trim()}</span>, a password-reset link is on
              its way. It expires soon — check spam if you don&apos;t see it.
            </p>
          </div>
          <Link href="/login" className="mt-5 block">
            <Button className="w-full !py-3" variant="secondary">
              Back to sign in
            </Button>
          </Link>
        </div>
      ) : (
        <form onSubmit={submit} className="space-y-4">
          {error && (
            <div
              className="flex items-start gap-2.5 rounded-xl bg-red-50 p-3.5 text-sm text-red-700 ring-1 ring-inset ring-red-200"
              role="alert"
            >
              <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden />
              {error}
            </div>
          )}
          <Field label="Email address">
            <div className="relative">
              <MailOpen className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden />
              <Input
                type="email"
                autoComplete="email"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="you@company.com"
                className="pl-10"
              />
            </div>
          </Field>
          <Button type="submit" loading={submitting} className="w-full !py-3">
            Send reset link
          </Button>
          <div className="text-center">
            <Link
              href="/login"
              className="text-sm font-medium text-slate-500 transition-colors hover:text-brand-700"
            >
              ← Back to sign in
            </Link>
          </div>
        </form>
      )}
    </AuthShell>
  );
}
