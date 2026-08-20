"use client";

import { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import { RequireAuth } from "@/components/RequireAuth";
import { CheckResult } from "@/components/CheckResult";
import type { DomainCheck } from "@/lib/types";

function ReviewQueue() {
  const { can } = useAuth();
  const [items, setItems] = useState<DomainCheck[]>([]);
  const [notes, setNotes] = useState<Record<number, string>>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const response = await api.reviewQueue();
      setItems(response.data);
    } catch {
      setError("Could not load the review queue. Is the backend running?");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  async function decide(id: number, decision: "approved" | "rejected") {
    setBusyId(id);
    try {
      await api.submitReview(id, decision, notes[id] ?? "");
      setItems((current) => current.filter((item) => item.id !== id));
    } catch {
      setError("Could not save that decision.");
    } finally {
      setBusyId(null);
    }
  }

  if (!can("review")) {
    return (
      <p className="rounded bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950 dark:text-amber-300">
        Your role does not have review permissions.
      </p>
    );
  }

  return (
    <div className="space-y-6">
      <div>
        <h1 className="mb-1 text-2xl font-semibold">Review queue</h1>
        <p className="text-sm text-slate-500 dark:text-slate-400">
          Checks the rules engine could not decide automatically. Your decision is stored
          alongside the automated verdict, never replacing it.
        </p>
      </div>

      {error && (
        <p className="rounded bg-rose-50 px-3 py-2 text-sm text-rose-700 dark:bg-rose-950 dark:text-rose-300">
          {error}
        </p>
      )}

      {loading ? (
        <p className="text-sm text-slate-500">Loading…</p>
      ) : items.length === 0 ? (
        <p className="text-sm text-slate-500">Nothing awaiting review.</p>
      ) : (
        <div className="space-y-8">
          {items.map((item) => (
            <div
              key={item.id}
              className="rounded-lg border border-slate-200 p-4 dark:border-slate-800"
            >
              <CheckResult check={item} />

              <div className="mt-4 space-y-2 border-t border-slate-200 pt-4 dark:border-slate-800">
                <textarea
                  placeholder="Notes (optional)"
                  value={notes[item.id] ?? ""}
                  onChange={(e) =>
                    setNotes((current) => ({ ...current, [item.id]: e.target.value }))
                  }
                  rows={2}
                  className="w-full rounded border border-slate-300 px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900"
                />
                <div className="flex gap-2">
                  <button
                    onClick={() => decide(item.id, "approved")}
                    disabled={busyId === item.id}
                    className="rounded bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-60"
                  >
                    Approve
                  </button>
                  <button
                    onClick={() => decide(item.id, "rejected")}
                    disabled={busyId === item.id}
                    className="rounded bg-rose-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-rose-700 disabled:opacity-60"
                  >
                    Reject
                  </button>
                </div>
              </div>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}

export default function ReviewPage() {
  return (
    <RequireAuth>
      <ReviewQueue />
    </RequireAuth>
  );
}
