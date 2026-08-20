import type { ContentAnalysis } from "@/lib/types";

const CLASSIFIER_HINTS: Record<string, string> = {
  openai_insufficient_quota:
    "OpenAI account has no billing credit — add credit to enable niche detection.",
  openai_api_key_not_configured: "No OpenAI API key configured.",
  openai_unauthorized: "OpenAI rejected the API key.",
  openai_rate_limited: "OpenAI rate limit hit — will work on a retry.",
  openai_unavailable: "OpenAI was unreachable.",
  no_evidence_to_classify: "The crawler could not retrieve any content to classify.",
};

/**
 * The niche is only available when the AI classifier ran. Rather than silently showing
 * a blank, this explains *why* it's missing — a missing niche is almost always a
 * configuration problem the user can fix.
 */
export function NicheBadge({ content }: { content: ContentAnalysis }) {
  if (content.niche) {
    return (
      <span className="inline-flex items-center gap-1.5">
        <span className="inline-flex items-center rounded-md bg-indigo-100 px-2 py-0.5 text-sm font-medium text-indigo-800 ring-1 ring-inset ring-indigo-600/20 dark:bg-indigo-950 dark:text-indigo-300 dark:ring-indigo-400/30">
          {content.niche}
        </span>
        {content.niche_confidence !== null && (
          <span className="text-xs text-slate-500 dark:text-slate-400">
            {(content.niche_confidence * 100).toFixed(0)}% confident
          </span>
        )}
      </span>
    );
  }

  if (content.status === "found") {
    return (
      <span className="text-sm text-slate-500 dark:text-slate-400">
        not classified — rejected on content grounds
      </span>
    );
  }

  const hint = content.classifier_error
    ? (CLASSIFIER_HINTS[content.classifier_error] ?? content.classifier_error)
    : "The AI classifier did not run.";

  return (
    <span
      className="text-sm text-amber-700 dark:text-amber-400"
      title={content.classifier_error ?? undefined}
    >
      unavailable — {hint}
    </span>
  );
}
