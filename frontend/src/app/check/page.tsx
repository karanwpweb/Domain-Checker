"use client";

import { useEffect, useRef, useState } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import { api, ApiError, getToken } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import { RequireAuth } from "@/components/RequireAuth";
import { CheckResult } from "@/components/CheckResult";
import {
  Alert,
  EmptyState,
  fieldClass,
  monoFieldClass,
  PageHeader,
  panelClass,
  primaryBtnClass,
  secondaryBtnClass,
} from "@/components/ui";
import type { DomainCheck } from "@/lib/types";

type Mode = "single" | "paste" | "sheet";

const STATUS_LABELS: Record<string, string> = {
  queued: "Queued — waiting for a worker",
  processing: "Crawling the site and fetching metrics…",
  completed: "Done",
  failed_technical_check: "Failed technical check",
};

function ModeTabs({
  mode,
  onChange,
}: {
  mode: Mode;
  onChange: (mode: Mode) => void;
}) {
  const tabs: { id: Mode; label: string }[] = [
    { id: "single", label: "Single" },
    { id: "paste", label: "Paste list" },
    { id: "sheet", label: "Upload sheet" },
  ];

  return (
    <div className="inline-flex rounded-xl border border-[var(--rule)] bg-[var(--surface-2)]/50 p-1">
      {tabs.map((tab) => (
        <button
          key={tab.id}
          type="button"
          onClick={() => onChange(tab.id)}
          className={`rounded-lg px-3.5 py-1.5 text-sm transition ${
            mode === tab.id
              ? "bg-[var(--surface)] font-semibold text-[var(--foreground)] shadow-sm"
              : "text-[var(--ink-soft)] hover:text-[var(--foreground)]"
          }`}
        >
          {tab.label}
        </button>
      ))}
    </div>
  );
}

function Checker() {
  const { can } = useAuth();
  const router = useRouter();
  const [mode, setMode] = useState<Mode>("single");
  const [domain, setDomain] = useState("");
  const [paste, setPaste] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const [check, setCheck] = useState<DomainCheck | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [lastBulkId, setLastBulkId] = useState<string | null>(null);
  const pollRef = useRef<ReturnType<typeof setInterval> | null>(null);

  useEffect(() => {
    setLastBulkId(window.localStorage.getItem("domain_checker_last_bulk_id"));
  }, []);

  useEffect(() => {
    if (!check || check.status === "completed" || check.status === "failed_technical_check") {
      if (pollRef.current) clearInterval(pollRef.current);
      return;
    }

    pollRef.current = setInterval(async () => {
      try {
        const { data } = await api.getCheck(check.id);
        setCheck(data);
      } catch {
        /* keep polling */
      }
    }, 2000);

    return () => {
      if (pollRef.current) clearInterval(pollRef.current);
    };
  }, [check]);

  async function onSingleSubmit(event: React.FormEvent) {
    event.preventDefault();
    setError(null);
    setCheck(null);
    setSubmitting(true);

    try {
      const { data } = await api.submitDomain(domain);
      setCheck(data);
    } catch (err) {
      setError(
        err instanceof ApiError
          ? (err.errors?.domain?.[0] ?? err.message)
          : "Could not reach the API. Is the backend running?",
      );
    } finally {
      setSubmitting(false);
    }
  }

  async function onBulkSubmit(event: React.FormEvent) {
    event.preventDefault();
    setError(null);
    setSubmitting(true);

    try {
      const { data } =
        mode === "sheet" && file
          ? await api.createBulkFromFile(file)
          : await api.createBulkFromPaste(paste);

      if (typeof window !== "undefined") {
        window.localStorage.setItem("domain_checker_last_bulk_id", String(data.id));
        setLastBulkId(String(data.id));
      }
      router.push(`/bulk/${data.id}`);
    } catch (err) {
      setError(
        err instanceof ApiError
          ? (err.errors?.domains?.[0] ?? err.errors?.file?.[0] ?? err.message)
          : "Could not reach the API. Is the backend running?",
      );
    } finally {
      setSubmitting(false);
    }
  }

  function downloadSample() {
    const token = getToken();
    const url = api.sampleBulkUrl();
    fetch(url, {
      headers: {
        Accept: "text/csv",
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
    })
      .then(async (res) => {
        if (!res.ok) throw new Error("download failed");
        const blob = await res.blob();
        const href = URL.createObjectURL(blob);
        const a = document.createElement("a");
        a.href = href;
        a.download = "domain-checker-sample.csv";
        a.click();
        URL.revokeObjectURL(href);
      })
      .catch(() => setError("Could not download the sample file."));
  }

  const pending =
    check && check.status !== "completed" && check.status !== "failed_technical_check";

  return (
    <div className="space-y-6">
      <PageHeader
        title="Check domains"
        description="Run one domain, paste a list, or upload a spreadsheet. Multi runs are queued and survive page reload."
        action={<ModeTabs mode={mode} onChange={setMode} />}
      />

      {lastBulkId && mode !== "single" && (
        <Alert tone="info">
          Resume your last batch:{" "}
          <Link href={`/bulk/${lastBulkId}`} className="font-medium underline">
            Open batch #{lastBulkId}
          </Link>
        </Alert>
      )}

      {!can("submit") ? (
        <Alert tone="warn">
          Your role is read-only. You can browse history and results, but not submit checks.
        </Alert>
      ) : mode === "single" ? (
        <form
          key="single"
          onSubmit={onSingleSubmit}
          className={`${panelClass} p-4 sm:p-5`}
        >
          <div className="flex flex-col gap-3 sm:flex-row">
            <input
              type="text"
              required
              placeholder="example.com"
              value={domain}
              onChange={(e) => setDomain(e.target.value)}
              className={`min-w-0 flex-1 ${monoFieldClass}`}
            />
            <button type="submit" disabled={submitting} className={primaryBtnClass}>
              {submitting ? "Submitting…" : "Check domain"}
            </button>
          </div>
        </form>
      ) : mode === "paste" ? (
        <form
          key="paste"
          onSubmit={onBulkSubmit}
          className={`${panelClass} space-y-4 p-4 sm:p-5`}
        >
          <textarea
            required
            rows={8}
            placeholder={"example.com\nwikipedia.org\nhttps://www.nytimes.com/"}
            value={paste}
            onChange={(e) => setPaste(e.target.value)}
            className={`${monoFieldClass} min-h-40`}
          />
          <p className="text-xs text-[var(--ink-faint)]">
            One domain per line, or separate with commas. Max 500 domains per batch.
          </p>
          <button type="submit" disabled={submitting} className={primaryBtnClass}>
            {submitting ? "Starting…" : "Start batch"}
          </button>
        </form>
      ) : (
        <form
          key="sheet"
          onSubmit={onBulkSubmit}
          className={`${panelClass} space-y-4 p-4 sm:p-5`}
        >
          <div className="flex flex-wrap items-center gap-3">
            <input
              type="file"
              accept=".csv,.txt,.xlsx,.xls"
              required
              onChange={(e) => setFile(e.target.files?.[0] ?? null)}
              className={`${fieldClass} max-w-md file:mr-3 file:rounded-lg file:border-0 file:bg-[var(--accent-soft)] file:px-3 file:py-1.5 file:text-sm file:font-medium`}
            />
            <button type="button" onClick={downloadSample} className={secondaryBtnClass}>
              Download sample CSV
            </button>
          </div>
          <p className="text-xs text-[var(--ink-faint)]">
            CSV or Excel (.xlsx). Prefer a <code className="font-mono">domain</code> column.
            Max 500 rows.
          </p>
          <button
            type="submit"
            disabled={submitting || !file}
            className={primaryBtnClass}
          >
            {submitting ? "Uploading…" : "Upload and start"}
          </button>
        </form>
      )}

      {error && <Alert>{error}</Alert>}

      {mode === "single" && pending && (
        <div className={`${panelClass} p-5`}>
          <div className="flex items-center gap-3">
            <span className="h-2.5 w-2.5 animate-pulse rounded-full bg-[var(--accent)]" />
            <p className="text-sm font-medium">{STATUS_LABELS[check.status] ?? check.status}</p>
          </div>
        </div>
      )}

      {mode === "single" && check && !pending && (
        <div className={`${panelClass} p-4 sm:p-6`}>
          <CheckResult check={check} />
        </div>
      )}

      {mode === "single" && !check && !error && can("submit") && (
        <EmptyState>Results will show here after you check a domain.</EmptyState>
      )}
    </div>
  );
}

export default function CheckPage() {
  return (
    <RequireAuth>
      <Checker />
    </RequireAuth>
  );
}
