"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { api } from "@/lib/api";
import { RequireAuth } from "@/components/RequireAuth";
import { VerdictBadge } from "@/components/VerdictBadge";
import {
  classifierErrorLabel,
  classifierErrorNeedsAction,
  classifierErrorShort,
  crawlStatusLabel,
} from "@/lib/explain";
import {
  Alert,
  EmptyState,
  fieldClass,
  PageHeader,
  panelClass,
} from "@/components/ui";
import type { BulkJob, DomainCheck } from "@/lib/types";

const VERDICTS = ["", "pass", "review", "fail", "error"] as const;

function History() {
  const [checks, setChecks] = useState<DomainCheck[]>([]);
  const [batches, setBatches] = useState<BulkJob[]>([]);
  const [verdict, setVerdict] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [checksResponse, batchesResponse] = await Promise.all([
        api.listChecks(verdict ? { verdict } : {}),
        api.listBulkJobs(),
      ]);
      setChecks(checksResponse.data);
      setBatches(batchesResponse.data);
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
    <div className="space-y-8">
      <PageHeader
        title="History"
        description="Batches and individual checks, newest first."
        action={
          <label className="flex items-center gap-2 text-sm">
            <span className="text-[var(--ink-soft)]">Verdict</span>
            <select
              value={verdict}
              onChange={(e) => setVerdict(e.target.value)}
              className={`${fieldClass} w-auto min-w-28 py-2`}
            >
              {VERDICTS.map((v) => (
                <option key={v} value={v}>
                  {v === "" ? "All" : v}
                </option>
              ))}
            </select>
          </label>
        }
      />

      {error && <Alert>{error}</Alert>}

      <section className="space-y-3">
        <h2 className="text-sm font-semibold tracking-tight">Batches</h2>
        {loading ? (
          <p className="text-sm text-[var(--ink-soft)]">Loading…</p>
        ) : batches.length === 0 ? (
          <EmptyState>
            No batches yet.{" "}
            <Link href="/check" className="font-medium text-[var(--accent-strong)] hover:underline">
              Paste a list or upload a sheet
            </Link>
            .
          </EmptyState>
        ) : (
          <div className={`${panelClass} overflow-hidden`}>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="border-b border-[var(--rule)] bg-[var(--surface-2)]/60 text-left text-[11px] uppercase tracking-[0.08em] text-[var(--ink-faint)]">
                  <tr>
                    <th className="px-4 py-3 font-medium">Batch</th>
                    <th className="px-4 py-3 font-medium">Source</th>
                    <th className="px-4 py-3 font-medium">Status</th>
                    <th className="px-4 py-3 text-right font-medium">Progress</th>
                    <th className="px-4 py-3 font-medium">Created</th>
                  </tr>
                </thead>
                <tbody>
                  {batches.map((job) => {
                    const total = job.counts?.total ?? 0;
                    const done =
                      (job.counts?.completed ?? 0) +
                      (job.counts?.failed ?? 0) +
                      (job.counts?.cancelled ?? 0);
                    return (
                      <tr
                        key={job.id}
                        className="border-b border-[var(--rule)] last:border-0 hover:bg-[var(--surface-2)]/40"
                      >
                        <td className="px-4 py-3.5">
                          <Link
                            href={`/bulk/${job.id}`}
                            className="font-medium text-[var(--accent-strong)] hover:underline"
                          >
                            #{job.id}
                          </Link>
                        </td>
                        <td className="px-4 py-3.5 text-[var(--ink-soft)]">{job.filename}</td>
                        <td className="px-4 py-3.5 text-xs capitalize text-[var(--ink-soft)]">
                          {job.status}
                        </td>
                        <td className="px-4 py-3.5 text-right tabular-nums text-[var(--ink-soft)]">
                          {done}/{total}
                        </td>
                        <td className="px-4 py-3.5 text-xs text-[var(--ink-faint)]">
                          {job.created_at
                            ? new Date(job.created_at).toLocaleString()
                            : "—"}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>
        )}
      </section>

      <section className="space-y-3">
        <h2 className="text-sm font-semibold tracking-tight">Checks</h2>
        {loading ? (
          <p className="text-sm text-[var(--ink-soft)]">Loading…</p>
        ) : checks.length === 0 ? (
          <EmptyState>
            No checks yet.{" "}
            <Link href="/check" className="font-medium text-[var(--accent-strong)] hover:underline">
              Run one
            </Link>
            .
          </EmptyState>
        ) : (
          <div className={`${panelClass} overflow-hidden`}>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="border-b border-[var(--rule)] bg-[var(--surface-2)]/60 text-left text-[11px] uppercase tracking-[0.08em] text-[var(--ink-faint)]">
                  <tr>
                    <th className="px-4 py-3 font-medium">Domain</th>
                    <th className="px-4 py-3 font-medium">Batch</th>
                    <th className="px-4 py-3 font-medium">Verdict</th>
                    <th className="px-4 py-3 font-medium">Category</th>
                    <th className="px-4 py-3 text-right font-medium">DR</th>
                    <th className="px-4 py-3 text-right font-medium">US traffic</th>
                    <th className="px-4 py-3 font-medium">Checked</th>
                  </tr>
                </thead>
                <tbody>
                  {checks.map((check) => (
                    <tr
                      key={check.id}
                      className="border-b border-[var(--rule)] last:border-0 hover:bg-[var(--surface-2)]/40"
                    >
                      <td className="px-4 py-3.5">
                        <Link
                          href={`/checks/${check.id}`}
                          className="font-mono text-[13px] text-[var(--accent-strong)] hover:underline"
                        >
                          {check.domain ?? check.raw_input}
                        </Link>
                      </td>
                      <td className="px-4 py-3.5">
                        {check.bulk_job_id ? (
                          <Link
                            href={`/bulk/${check.bulk_job_id}`}
                            className="text-xs text-[var(--accent-strong)] hover:underline"
                          >
                            #{check.bulk_job_id}
                          </Link>
                        ) : (
                          <span className="text-xs text-[var(--ink-faint)]">—</span>
                        )}
                      </td>
                      <td className="px-4 py-3.5">
                        {check.qualification ? (
                          <span className="flex flex-col items-start gap-1">
                            <VerdictBadge verdict={check.qualification.automated_status} />
                            {crawlStatusLabel(check.qualification.reason) && (
                              <span className="text-[11px] font-medium text-[var(--review)]">
                                {crawlStatusLabel(check.qualification.reason)}
                              </span>
                            )}
                          </span>
                        ) : (
                          <span className="text-xs text-[var(--ink-faint)]">{check.status}</span>
                        )}
                      </td>
                      <td className="px-4 py-3.5 text-[var(--ink-soft)]">
                        {check.content_analysis?.niche ??
                          (check.content_analysis?.classifier_error ? (
                            <span
                              className={
                                classifierErrorNeedsAction(
                                  check.content_analysis.classifier_error,
                                )
                                  ? "text-xs font-medium text-[var(--fail)]"
                                  : "text-xs text-[var(--ink-faint)]"
                              }
                              title={
                                classifierErrorLabel(
                                  check.content_analysis.classifier_error,
                                ) ?? undefined
                              }
                            >
                              {classifierErrorShort(check.content_analysis.classifier_error)}
                            </span>
                          ) : (
                            "—"
                          ))}
                      </td>
                      <td className="px-4 py-3.5 text-right tabular-nums">
                        {check.metrics?.dr ?? "—"}
                      </td>
                      <td className="px-4 py-3.5 text-right tabular-nums">
                        {check.metrics?.us_traffic?.toLocaleString("en-US") ?? "—"}
                      </td>
                      <td className="px-4 py-3.5 text-xs text-[var(--ink-faint)]">
                        {check.submitted_at
                          ? new Date(check.submitted_at).toLocaleString()
                          : "—"}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        )}
      </section>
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
