"use client";

import { describeReason, explain } from "@/lib/explain";
import type { DomainCheck } from "@/lib/types";
import { VerdictBadge } from "./VerdictBadge";
import { NicheBadge } from "./NicheBadge";

const num = (v: number | null | undefined) =>
  v === null || v === undefined ? "—" : v.toLocaleString("en-US");

export function CheckResult({ check }: { check: DomainCheck }) {
  const verdict = check.qualification?.automated_status;
  const metrics = check.metrics;
  const content = check.content_analysis;

  return (
    <div className="space-y-6">
      <header className="flex flex-wrap items-center gap-3 border-b border-slate-200 pb-4 dark:border-slate-800">
        <h2 className="font-mono text-xl font-semibold">
          {check.domain ?? check.raw_input}
        </h2>
        {verdict && <VerdictBadge verdict={verdict} large />}
        {check.submitted_at && (
          <span className="text-sm text-slate-500 dark:text-slate-400">
            checked {new Date(check.submitted_at).toLocaleString()}
          </span>
        )}
      </header>

      {content && (
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-sm font-medium text-slate-500 dark:text-slate-400">
            Niche
          </span>
          <NicheBadge content={content} />
        </div>
      )}

      {check.qualification && (
        <section className="rounded-lg border border-slate-200 bg-slate-50 p-4 dark:border-slate-800 dark:bg-slate-900/50">
          <ul className="space-y-1.5 text-sm">
            {explain(check).map((line, i) => (
              <li key={i} className="flex gap-2">
                <span
                  aria-hidden
                  className={
                    line.ok
                      ? "text-emerald-600 dark:text-emerald-400"
                      : "text-rose-600 dark:text-rose-400"
                  }
                >
                  {line.ok ? "✓" : "✕"}
                </span>
                <span>{line.text}</span>
              </li>
            ))}
          </ul>
          <p className="mt-3 border-t border-slate-200 pt-3 text-sm text-slate-600 dark:border-slate-800 dark:text-slate-400">
            {describeReason(check.qualification.reason)}
          </p>
        </section>
      )}

      <div className="grid gap-6 sm:grid-cols-2">
        <section>
          <h3 className="mb-2 text-sm font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">
            Restricted content
          </h3>
          {content ? (
            <dl className="space-y-1 text-sm">
              <Row label="Status" value={content.status.replace("_", " ")} />
              <Row label="Niche" value={content.niche ?? "—"} />
              <Row label="Restricted category" value={content.category ?? "—"} />
              <Row
                label="Confidence"
                value={
                  content.confidence === null
                    ? "—"
                    : `${(content.confidence * 100).toFixed(0)}%`
                }
              />
              <Row label="Analyzed by" value={content.analysis_source ?? "—"} />
              <Row label="Reason" value={content.reason} />
              {content.niche_reason && (
                <div className="pt-1">
                  <dt className="text-slate-500 dark:text-slate-400">Niche rationale</dt>
                  <dd className="mt-0.5 text-xs">{content.niche_reason}</dd>
                </div>
              )}
              {content.evidence_refs && content.evidence_refs.length > 0 && (
                <div className="pt-2">
                  <dt className="text-slate-500 dark:text-slate-400">Evidence</dt>
                  <dd className="mt-1 max-h-32 space-y-0.5 overflow-y-auto">
                    {content.evidence_refs.slice(0, 20).map((url) => (
                      <div key={url} className="truncate font-mono text-xs">
                        {url}
                      </div>
                    ))}
                  </dd>
                </div>
              )}
            </dl>
          ) : (
            <p className="text-sm text-slate-500">Not analyzed yet.</p>
          )}
        </section>

        <section>
          <h3 className="mb-2 text-sm font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">
            Metrics
          </h3>
          {metrics ? (
            <dl className="space-y-1 text-sm">
              <Row label="Domain Rating" value={metrics.dr ?? "—"} />
              <Row label="Worldwide traffic" value={num(metrics.worldwide_traffic)} />
              <Row label="US traffic" value={num(metrics.us_traffic)} />
              <Row
                label="US share"
                value={
                  metrics.us_share === null
                    ? "—"
                    : `${(metrics.us_share * 100).toFixed(1)}%`
                }
              />
              {metrics.errors && metrics.errors.length > 0 && (
                <div className="pt-2 text-xs text-amber-700 dark:text-amber-400">
                  {metrics.errors.map((e) => (
                    <div key={e}>{e}</div>
                  ))}
                </div>
              )}
            </dl>
          ) : (
            <p className="text-sm text-slate-500">
              {content?.status === "found"
                ? "Skipped — restricted content is a hard rejection, so no API credits were spent."
                : "Not fetched yet."}
            </p>
          )}
        </section>
      </div>

      {check.manual_review && (
        <section className="rounded-lg border border-slate-200 p-4 dark:border-slate-800">
          <h3 className="mb-2 text-sm font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">
            Human decision
          </h3>
          <p className="text-sm">
            <strong className="capitalize">{check.manual_review.decision}</strong>
            {check.manual_review.notes ? ` — ${check.manual_review.notes}` : ""}
          </p>
          <p className="mt-1 text-xs text-slate-500">
            The automated verdict above is preserved unchanged.
          </p>
        </section>
      )}
    </div>
  );
}

function Row({ label, value }: { label: string; value: string | number }) {
  return (
    <div className="flex justify-between gap-4">
      <dt className="text-slate-500 dark:text-slate-400">{label}</dt>
      <dd className="text-right font-medium">{value}</dd>
    </div>
  );
}
