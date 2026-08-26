"use client";

import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "@/lib/api";
import { Alert, fieldClass, monoFieldClass, panelClass, primaryBtnClass, secondaryBtnClass } from "./ui";
import type { ManagedRestrictedCategory, TermType } from "@/lib/types";

const TERM_TYPES: { value: TermType; label: string; hint: string }[] = [
  { value: "keyword", label: "Keyword", hint: "Matched as a whole word in page text and article URLs." },
  { value: "phrase", label: "Phrase", hint: "Several words matched together, e.g. “free spins bonus”." },
  { value: "url_pattern", label: "URL pattern", hint: "Matched anywhere in a URL, e.g. /casino/. A hit fails the domain outright." },
  { value: "exclusion", label: "Exclusion", hint: "Suppresses a match, e.g. “regulation” to allow news coverage." },
];

const TYPE_STYLES: Record<TermType, string> = {
  keyword: "bg-[var(--surface-2)] text-[var(--ink-soft)]",
  phrase: "bg-[var(--surface-2)] text-[var(--ink-soft)]",
  url_pattern: "bg-[var(--fail-bg)] text-[var(--fail)]",
  exclusion: "bg-[var(--pass-bg)] text-[var(--pass)]",
};

export function RestrictedCategoryEditor() {
  const [categories, setCategories] = useState<ManagedRestrictedCategory[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [newCategory, setNewCategory] = useState("");
  const [termDraft, setTermDraft] = useState<Record<number, { term: string; type: TermType }>>({});

  const load = useCallback(async () => {
    try {
      const { data } = await api.listRestrictedCategories();
      setCategories(data);
    } catch {
      setError("Could not load restricted categories.");
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  /** Every mutation returns the full list, so state stays in step with the server. */
  async function run(action: () => Promise<{ data: ManagedRestrictedCategory[] }>) {
    setBusy(true);
    setError(null);
    try {
      const { data } = await action();
      setCategories(data);
      return true;
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "That change could not be saved.");
      return false;
    } finally {
      setBusy(false);
    }
  }

  function draftFor(id: number) {
    return termDraft[id] ?? { term: "", type: "keyword" as TermType };
  }

  return (
    <section className={`${panelClass} space-y-5 p-5 sm:p-6`}>
      <div>
        <h2 className="text-base font-semibold">Restricted content categories</h2>
        <p className="mt-1 text-sm text-[var(--ink-soft)]">
          A domain fails immediately if an enabled category is found. Add terms here when a
          domain slips through — the next check picks them up, no deploy needed.
        </p>
      </div>

      {error && <Alert>{error}</Alert>}

      <form
        onSubmit={async (e) => {
          e.preventDefault();
          if (!newCategory.trim()) return;
          if (await run(() => api.createRestrictedCategory(newCategory.trim()))) {
            setNewCategory("");
          }
        }}
        className="flex flex-col gap-2 sm:flex-row"
      >
        <input
          type="text"
          placeholder="New category, e.g. Payday Loans"
          value={newCategory}
          onChange={(e) => setNewCategory(e.target.value)}
          className={`min-w-0 flex-1 ${fieldClass}`}
        />
        <button type="submit" disabled={busy} className={primaryBtnClass}>
          Add category
        </button>
      </form>

      {categories === null ? (
        <p className="text-sm text-[var(--ink-soft)]">Loading…</p>
      ) : (
        <div className="space-y-4">
          {categories.map((category) => {
            const draft = draftFor(category.id);
            return (
              <div
                key={category.id}
                className="rounded-xl border border-[var(--rule)] p-4"
              >
                <div className="flex flex-wrap items-center gap-3">
                  <label className="flex items-center gap-2 text-sm font-medium">
                    <input
                      type="checkbox"
                      checked={category.enabled}
                      disabled={busy}
                      onChange={(e) =>
                        run(() =>
                          api.updateRestrictedCategory(category.id, {
                            enabled: e.target.checked,
                          }),
                        )
                      }
                      className="h-4 w-4 accent-[var(--accent)]"
                    />
                    {category.label}
                  </label>
                  <span className="font-mono text-xs text-[var(--ink-faint)]">
                    {category.slug}
                  </span>
                  <span className="text-xs text-[var(--ink-faint)]">
                    {category.terms.length} term{category.terms.length === 1 ? "" : "s"}
                  </span>
                  <button
                    type="button"
                    disabled={busy}
                    onClick={() => {
                      if (
                        window.confirm(
                          `Delete “${category.label}” and all ${category.terms.length} of its terms? Past verdicts keep their recorded reason.`,
                        )
                      ) {
                        run(() => api.deleteRestrictedCategory(category.id));
                      }
                    }}
                    className="ml-auto text-xs font-medium text-[var(--fail)] hover:underline"
                  >
                    Delete category
                  </button>
                </div>

                {category.terms.length > 0 && (
                  <div className="mt-3 flex flex-wrap gap-1.5">
                    {category.terms.map((term) => (
                      <span
                        key={term.id}
                        className={`inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-xs ${TYPE_STYLES[term.type]}`}
                        title={term.type.replace("_", " ")}
                      >
                        <span className="font-mono">{term.term}</span>
                        {term.type !== "keyword" && (
                          <span className="opacity-70">· {term.type.replace("_", " ")}</span>
                        )}
                        <button
                          type="button"
                          disabled={busy}
                          onClick={() => run(() => api.deleteRestrictedTerm(term.id))}
                          aria-label={`Remove ${term.term}`}
                          className="ml-0.5 opacity-60 hover:opacity-100"
                        >
                          ×
                        </button>
                      </span>
                    ))}
                  </div>
                )}

                <form
                  onSubmit={async (e) => {
                    e.preventDefault();
                    if (!draft.term.trim()) return;
                    const ok = await run(() =>
                      api.addRestrictedTerm(category.id, draft.term.trim(), draft.type),
                    );
                    if (ok) {
                      setTermDraft((d) => ({ ...d, [category.id]: { term: "", type: draft.type } }));
                    }
                  }}
                  className="mt-3 flex flex-col gap-2 sm:flex-row"
                >
                  <input
                    type="text"
                    placeholder="Add a term, e.g. sportsbook"
                    value={draft.term}
                    onChange={(e) =>
                      setTermDraft((d) => ({
                        ...d,
                        [category.id]: { ...draft, term: e.target.value },
                      }))
                    }
                    className={`min-w-0 flex-1 ${monoFieldClass}`}
                  />
                  <select
                    value={draft.type}
                    onChange={(e) =>
                      setTermDraft((d) => ({
                        ...d,
                        [category.id]: { ...draft, type: e.target.value as TermType },
                      }))
                    }
                    className={`${fieldClass} sm:w-44`}
                  >
                    {TERM_TYPES.map((t) => (
                      <option key={t.value} value={t.value}>
                        {t.label}
                      </option>
                    ))}
                  </select>
                  <button type="submit" disabled={busy} className={secondaryBtnClass}>
                    Add term
                  </button>
                </form>
                <p className="mt-1.5 text-xs text-[var(--ink-faint)]">
                  {TERM_TYPES.find((t) => t.value === draft.type)?.hint}
                </p>
              </div>
            );
          })}
        </div>
      )}
    </section>
  );
}
