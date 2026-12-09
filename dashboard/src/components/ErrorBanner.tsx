"use client";

import { AlertTriangle, RefreshCw } from "lucide-react";
import { Button } from "./ui/Button";

/** Inline banner shown when the API can't be reached or returns an error. */
export function ErrorBanner({ message, onRetry }: { message: string; onRetry?: () => void }) {
  return (
    <div className="mb-6 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4" role="alert">
      <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-amber-600" aria-hidden />
      <div className="flex-1">
        <p className="text-sm font-semibold text-amber-900">Couldn't load live data</p>
        <p className="mt-0.5 text-sm text-amber-800">{message}</p>
      </div>
      {onRetry && (
        <Button variant="secondary" size="sm" onClick={onRetry}>
          <RefreshCw className="h-3.5 w-3.5" aria-hidden />
          Retry
        </Button>
      )}
    </div>
  );
}
