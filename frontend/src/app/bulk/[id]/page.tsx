"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { api } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import { RequireAuth } from "@/components/RequireAuth";
import { VerdictBadge } from "@/components/VerdictBadge";
import {
  Alert,
  dangerBtnClass,
  EmptyState,
  PageHeader,
  panelClass,
  secondaryBtnClass,
} from "@/components/ui";
import type { BulkJob, DomainCheck } from "@/lib/types";

function BulkDetail() {
  const params = useParams<{ id: string }>();
  const id = Number(params.id);
  const { can } = useAuth();
  const [job, setJob] = useState<BulkJob | null>(null);
  const [checks, setChecks] = useState<DomainCheck[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [stopping, setStopping] = useState(false);

  const load = useCallback(async () => {
    if (!Number.isFinite(id)) {
      setError("Invalid batch id.");
      setLoading(false);
      return;
    }

    try {
      const response = await api.getBulkJob(id);
      setJob(response.data);
      setChecks(response.domain_checks.data);
      setError(null);
    } catch {
      setError("Could not load this batch. It may not exist or you may not have access.");
    } finally {
      setLoading(false);
    }
  }, [id]);

  useEffect(() => {
    load();
  }, [load]);

  useEffect(() => {
    if (!job || job.status === "completed" || job.status === "cancelled" || job.status === "failed") {
      return;
    }

    const timer = setInterval(load, 2500);
    return () => clearInterval(timer);
  }, [job, load]);

  async function stopBatch() {
    if (!job || !window.confirm("Stop remaining domains? Finished results are kept.")) {
      return;
    }
    setStopping(true);
    try {
      const { data } = await api.cancelBulkJob(job.id);
      setJob(data);
      await load();
    } catch {
      setError("Could not stop the batch.");
    } finally {
      setStopping(false);
    }
  }

  if (loading) {
    return <p className="text-sm text-[var(--ink-soft)]">Loading batch…</p>;
  }

  if (!job) {
    return <Alert>{error ?? "Batch not found."}</Alert>;
  }

  const counts = job.counts;
  const total = counts?.total ?? 0;
  const done =
    (counts?.completed ?? 0) + (counts?.failed ?? 0) + (counts?.cancelled ?? 0);
  const pct = total > 0 ? Math.round((done / total) * 100) : 0;
  const active = job.status === "queued" || job.status === "processing";

  return (
    <div className="space-y-6">
      <PageHeader
        title={`Batch #${job.id}`}
        description={`${job.filename} · ${job.status}`}
        action={
          <div className="flex flex-wrap gap-2">
            <Link href="/check" className={secondaryBtnClass}>
              New check
            </Link>
            {can("submit") && active && (
              <button
                type="button"
                onClick={stopBatch}
                disabled={stopping}
                className={dangerBtnClass}
              >
                {stopping ? "Stopping…" : "Stop batch"}
              </button>
            )}
          </div>
        }
      />

      {error && <Alert>{error}</Alert>}

      <section className={`${panelClass} space-y-4 p-5`}>
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <p className="text-sm font-medium">
              {active ? `Processing ${done} / ${total}` : `Finished ${done} / ${total}`}
            </p>
            <p className="mt-1 text-xs text-[var(--ink-faint)]">
              PASS {counts?.pass ?? 0} · REVIEW {counts?.review ?? 0} · FAIL {counts?.fail ?? 0}
              {(counts?.cancelled ?? 0) > 0 ? ` · Cancelled ${counts?.cancelled}` : ""}
            </p>
          </div>
          <p className="text-sm font-semibold tabular-nums">{pct}%</p>
        </div>
        <div className="h-2 overflow-hidden rounded-full bg-[var(--surface-2)]">
          <div
            className="h-full rounded-full bg-[var(--accent)] transition-all"
            style={{ width: `${pct}%` }}
          />
        </div>
        {job.summary?.over_cap && (
          <p className="text-xs text-[var(--warn)]">
            Input exceeded the 500-domain cap; only the first 500 valid domains were queued.
          </p>
        )}
      </section>

      {checks.length === 0 ? (
        <EmptyState>No domain checks in this batch yet.</EmptyState>
      ) : (
        <div className={`${panelClass} overflow-hidden`}>
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="border-b border-[var(--rule)] bg-[var(--surface-2)]/60 text-left text-[11px] uppercase tracking-[0.08em] text-[var(--ink-faint)]">
                <tr>
                  <th className="px-4 py-3 font-medium">Domain</th>
                  <th className="px-4 py-3 font-medium">Status</th>
                  <th className="px-4 py-3 font-medium">Verdict</th>
                  <th className="px-4 py-3 font-medium">Category</th>
                  <th className="px-4 py-3 text-right font-medium">DR</th>
                  <th className="px-4 py-3 text-right font-medium">US traffic</th>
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
                    <td className="px-4 py-3.5 text-xs capitalize text-[var(--ink-soft)]">
                      {check.status.replaceAll("_", " ")}
                    </td>
                    <td className="px-4 py-3.5">
                      {check.qualification ? (
                        <VerdictBadge verdict={check.qualification.automated_status} />
                      ) : (
                        "—"
                      )}
                    </td>
                    <td className="px-4 py-3.5 text-[var(--ink-soft)]">
                      {check.content_analysis?.niche ?? "—"}
                    </td>
                    <td className="px-4 py-3.5 text-right tabular-nums">
                      {check.metrics?.dr ?? "—"}
                    </td>
                    <td className="px-4 py-3.5 text-right tabular-nums">
                      {check.metrics?.us_traffic?.toLocaleString("en-US") ?? "—"}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </div>
  );
}

export default function BulkPage() {
  return (
    <RequireAuth>
      <BulkDetail />
    </RequireAuth>
  );
}
