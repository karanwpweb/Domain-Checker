"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { api } from "@/lib/api";
import { RequireAuth } from "@/components/RequireAuth";
import { CheckResult } from "@/components/CheckResult";
import { Alert, PageHeader, panelClass, secondaryBtnClass } from "@/components/ui";
import type { DomainCheck } from "@/lib/types";

function CheckDetail() {
  const params = useParams<{ id: string }>();
  const id = Number(params.id);
  const [check, setCheck] = useState<DomainCheck | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!Number.isFinite(id)) {
      setError("Invalid check id.");
      return;
    }

    api
      .getCheck(id)
      .then(({ data }) => setCheck(data))
      .catch(() => setError("Could not load this check."));
  }, [id]);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Check result"
        action={
          <div className="flex flex-wrap gap-2">
            {check?.bulk_job_id && (
              <Link href={`/bulk/${check.bulk_job_id}`} className={secondaryBtnClass}>
                Back to batch
              </Link>
            )}
            <Link href="/history" className={secondaryBtnClass}>
              History
            </Link>
          </div>
        }
      />

      {error && <Alert>{error}</Alert>}
      {!error && !check && <p className="text-sm text-[var(--ink-soft)]">Loading…</p>}
      {check && (
        <div className={`${panelClass} p-4 sm:p-6`}>
          <CheckResult check={check} />
        </div>
      )}
    </div>
  );
}

export default function CheckDetailPage() {
  return (
    <RequireAuth>
      <CheckDetail />
    </RequireAuth>
  );
}
