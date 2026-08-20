import type { Verdict } from "@/lib/types";

const STYLES: Record<Verdict, string> = {
  pass: "bg-emerald-100 text-emerald-800 ring-emerald-600/20 dark:bg-emerald-950 dark:text-emerald-300 dark:ring-emerald-400/30",
  review:
    "bg-amber-100 text-amber-900 ring-amber-600/20 dark:bg-amber-950 dark:text-amber-300 dark:ring-amber-400/30",
  fail: "bg-rose-100 text-rose-800 ring-rose-600/20 dark:bg-rose-950 dark:text-rose-300 dark:ring-rose-400/30",
  error:
    "bg-slate-200 text-slate-800 ring-slate-600/20 dark:bg-slate-800 dark:text-slate-300 dark:ring-slate-400/30",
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
      className={`inline-flex items-center rounded-md font-semibold uppercase tracking-wide ring-1 ring-inset ${
        large ? "px-3 py-1 text-base" : "px-2 py-0.5 text-xs"
      } ${STYLES[verdict]}`}
    >
      {verdict}
    </span>
  );
}
