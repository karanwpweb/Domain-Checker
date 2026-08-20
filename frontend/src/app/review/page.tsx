"use client";

import { useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import { RequireAuth } from "@/components/RequireAuth";
import { CheckResult } from "@/components/CheckResult";
import {
  Alert,
  dangerBtnClass,
  EmptyState,
  fieldClass,
  PageHeader,
  panelClass,
  successBtnClass,
} from "@/components/ui";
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
    return <Alert tone="warn">Your role does not have review permissions.</Alert>;
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Review queue"
        description="Domains the rules engine could not decide automatically. Your decision is stored next to the automated verdict."
      />

      {error && <Alert>{error}</Alert>}

      {loading ? (
        <p className="text-sm text-[var(--ink-soft)]">Loading…</p>
      ) : items.length === 0 ? (
        <EmptyState>Nothing awaiting review.</EmptyState>
      ) : (
        <div className="space-y-5">
          {items.map((item) => (
            <div key={item.id} className={`${panelClass} p-4 sm:p-6`}>
              <CheckResult check={item} />

              <div className="mt-5 space-y-3 border-t border-[var(--rule)] pt-5">
                <textarea
                  placeholder="Notes (optional)"
                  value={notes[item.id] ?? ""}
                  onChange={(e) =>
                    setNotes((current) => ({ ...current, [item.id]: e.target.value }))
                  }
                  rows={2}
                  className={fieldClass}
                />
                <div className="flex flex-wrap gap-2">
                  <button
                    onClick={() => decide(item.id, "approved")}
                    disabled={busyId === item.id}
                    className={successBtnClass}
                  >
                    Approve
                  </button>
                  <button
                    onClick={() => decide(item.id, "rejected")}
                    disabled={busyId === item.id}
                    className={dangerBtnClass}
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
