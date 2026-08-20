"use client";

import { useEffect, useRef, useState } from "react";
import { api, ApiError } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import { RequireAuth } from "@/components/RequireAuth";
import { CheckResult } from "@/components/CheckResult";
import type { DomainCheck } from "@/lib/types";

const STATUS_LABELS: Record<string, string> = {
  queued: "Queued — waiting for a worker",
  processing: "Crawling the site and fetching metrics…",
  completed: "Done",
  failed_technical_check: "Failed technical check",
};

function Checker() {
  const { can } = useAuth();
  const [domain, setDomain] = useState("");
  const [check, setCheck] = useState<DomainCheck | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const pollRef = useRef<ReturnType<typeof setInterval> | null>(null);

  // The check runs on a queue worker, so the result arrives asynchronously —
  // poll until the backend reports a terminal status.
  useEffect(() => {
    if (!check || check.status === "completed" || check.status === "failed_technical_check") {
      if (pollRef.current) clearInterval(pollRef.current);
      return;
    }

    pollRef.current = setInterval(async () => {
      try {
        const { data } = await api.getCheck(check.id);
        setCheck(data);
      } catch {
        /* keep polling — a transient failure shouldn't kill the view */
      }
    }, 2000);

    return () => {
      if (pollRef.current) clearInterval(pollRef.current);
    };
  }, [check]);

  async function onSubmit(event: React.FormEvent) {
    event.preventDefault();
    setError(null);
    setCheck(null);
    setSubmitting(true);

    try {
      const { data } = await api.submitDomain(domain);
      setCheck(data);
    } catch (err) {
      setError(
        err instanceof ApiError
          ? (err.errors?.domain?.[0] ?? err.message)
          : "Could not reach the API. Is the backend running?",
      );
    } finally {
      setSubmitting(false);
    }
  }

  const pending =
    check && check.status !== "completed" && check.status !== "failed_technical_check";

  return (
    <div className="space-y-8">
      <div>
        <h1 className="mb-1 text-2xl font-semibold">Check a domain</h1>
        <p className="text-sm text-slate-500 dark:text-slate-400">
          Enter a domain or URL — it will be normalized to the root domain automatically.
        </p>
      </div>

      {!can("submit") ? (
        <p className="rounded bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950 dark:text-amber-300">
          Your role is read-only. You can browse history and results, but not submit new
          checks.
        </p>
      ) : (
        <form onSubmit={onSubmit} className="flex flex-wrap gap-2">
          <input
            type="text"
            required
            placeholder="example.com"
            value={domain}
            onChange={(e) => setDomain(e.target.value)}
            className="min-w-64 flex-1 rounded border border-slate-300 px-3 py-2 font-mono text-sm dark:border-slate-700 dark:bg-slate-900"
          />
          <button
            type="submit"
            disabled={submitting}
            className="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60"
          >
            {submitting ? "Submitting…" : "Check"}
          </button>
        </form>
      )}

      {error && (
        <p className="rounded bg-rose-50 px-3 py-2 text-sm text-rose-700 dark:bg-rose-950 dark:text-rose-300">
          {error}
        </p>
      )}

      {pending && (
        <div className="rounded-lg border border-slate-200 p-4 dark:border-slate-800">
          <p className="text-sm font-medium">
            {STATUS_LABELS[check.status] ?? check.status}
          </p>
          <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">
            Requires a queue worker to be running:{" "}
            <code className="font-mono">php artisan queue:work</code>
          </p>
        </div>
      )}

      {check && !pending && <CheckResult check={check} />}
    </div>
  );
}

export default function CheckPage() {
  return (
    <RequireAuth>
      <Checker />
    </RequireAuth>
  );
}
