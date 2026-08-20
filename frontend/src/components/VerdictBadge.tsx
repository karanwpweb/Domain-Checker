import type { Verdict } from "@/lib/types";

const STYLES: Record<Verdict, string> = {
  pass: "bg-[var(--pass-bg)] text-[var(--pass)] ring-[color-mix(in_srgb,var(--pass)_25%,transparent)]",
  review:
    "bg-[var(--review-bg)] text-[var(--review)] ring-[color-mix(in_srgb,var(--review)_25%,transparent)]",
  fail: "bg-[var(--fail-bg)] text-[var(--fail)] ring-[color-mix(in_srgb,var(--fail)_25%,transparent)]",
  error:
    "bg-[var(--surface-2)] text-[var(--ink-soft)] ring-[color-mix(in_srgb,var(--ink-faint)_25%,transparent)]",
};

export function VerdictBadge({
  verdict,
  large = false,
}: {
  verdict: Verdict;
  large?: boolean;
}) {
  return (
    <span
      className={`inline-flex items-center rounded-full font-semibold uppercase tracking-[0.08em] ring-1 ring-inset ${
        large ? "px-3.5 py-1.5 text-sm" : "px-2.5 py-1 text-[11px]"
      } ${STYLES[verdict]}`}
    >
      {verdict}
    </span>
  );
}
