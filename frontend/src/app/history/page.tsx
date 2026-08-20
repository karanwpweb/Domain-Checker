"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { api } from "@/lib/api";
import { RequireAuth } from "@/components/RequireAuth";
import { VerdictBadge } from "@/components/VerdictBadge";
import type { DomainCheck } from "@/lib/types";

const VERDICTS = ["", "pass", "review", "fail", "error"] as const;

function History() {
  const [checks, setChecks] = useState<DomainCheck[]>([]);
  const [verdict, setVerdict] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const response = await api.listChecks(verdict ? { verdict } : {});
      setChecks(response.data);
    } catch {
      setError("Could not load history. Is the backend running?");
    } finally {
      setLoading(false);
    }
  }, [verdict]);

  useEffect(() => {
    load();
  }, [load]);

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="mb-1 text-2xl font-semibold">History</h1>
          <p className="text-sm text-slate-500 dark:text-slate-400">
            Every check that has been run, newest first.
          </p>
        </div>

        <label className="text-sm">
          <span className="mr-2 text-slate-500 dark:text-slate-400">Verdict</span>
          <select
            value={verdict}
            onChange={(e) => setVerdict(e.target.value)}
            className="rounded border border-slate-300 px-2 py-1 text-sm dark:border-slate-700 dark:bg-slate-900"
          >
            {VERDICTS.map((v) => (
              <option key={v} value={v}>
                {v === "" ? "All" : v}
              </option>
            ))}
          </select>
        </label>
      </div>

      {error && (
        <p className="rounded bg-rose-50 px-3 py-2 text-sm text-rose-700 dark:bg-rose-950 dark:text-rose-300">
          {error}
        </p>
      )}

      {loading ? (
        <p className="text-sm text-slate-500">Loading…</p>
      ) : checks.length === 0 ? (
        <p className="text-sm text-slate-500">
          No checks yet.{" "}
          <Link href="/check" className="text-blue-600 hover:underline dark:text-blue-400">
            Run one
          </Link>
          .
        </p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="border-b border-slate-200 text-left text-xs uppercase tracking-wide text-slate-500 dark:border-slate-800 dark:text-slate-400">
              <tr>
                <th className="py-2 pr-4">Domain</th>
                <th className="py-2 pr-4">Niche</th>
                <th className="py-2 pr-4">Verdict</th>
                <th className="py-2 pr-4 text-right">DR</th>
                <th className="py-2 pr-4 text-right">US traffic</th>
                <th className="py-2 pr-4">Reason</th>
                <th className="py-2">Checked</th>
              </tr>
            </thead>
            <tbody>
              {checks.map((check) => (
                <tr
                  key={check.id}
                  className="border-b border-slate-100 last:border-0 dark:border-slate-900"
                >
                  <td className="py-2 pr-4 font-mono">
                    {check.domain ?? check.raw_input}
                  </td>
                  <td className="py-2 pr-4">
                    {check.content_analysis?.niche ? (
                      <span className="inline-flex items-center rounded bg-indigo-100 px-1.5 py-0.5 text-xs font-medium text-indigo-800 dark:bg-indigo-950 dark:text-indigo-300">
                        {check.content_analysis.niche}
                      </span>
                    ) : (
                      <span className="text-xs text-slate-400">—</span>
                    )}
                  </td>
                  <td className="py-2 pr-4">
                    {check.qualification ? (
                      <VerdictBadge verdict={check.qualification.automated_status} />
                    ) : (
                      <span className="text-xs text-slate-500">{check.status}</span>
                    )}
                  </td>
                  <td className="py-2 pr-4 text-right">{check.metrics?.dr ?? "—"}</td>
                  <td className="py-2 pr-4 text-right">
                    {check.metrics?.us_traffic?.toLocaleString("en-US") ?? "—"}
                  </td>
                  <td className="py-2 pr-4 text-xs text-slate-600 dark:text-slate-400">
                    {check.qualification?.reason ?? "—"}
                  </td>
                  <td className="py-2 text-xs text-slate-500">
                    {check.submitted_at
                      ? new Date(check.submitted_at).toLocaleString()
                      : "—"}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}

export default function HistoryPage() {
  return (
    <RequireAuth>
      <History />
    </RequireAuth>
  );
}
