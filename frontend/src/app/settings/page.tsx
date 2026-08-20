"use client";

import { useEffect, useState } from "react";
import { api, ApiError } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import { RequireAuth } from "@/components/RequireAuth";
import {
  Alert,
  fieldClass,
  monoFieldClass,
  PageHeader,
  panelClass,
  primaryBtnClass,
  secondaryBtnClass,
} from "@/components/ui";
import type {
  ApiCreditsResult,
  AppSettings,
  QualificationThresholds,
} from "@/lib/types";

function SettingsForm() {
  const { can } = useAuth();
  const [settings, setSettings] = useState<AppSettings | null>(null);
  const [sharePercent, setSharePercent] = useState("10");
  const [ahrefsKey, setAhrefsKey] = useState("");
  const [semrushKey, setSemrushKey] = useState("");
  const [openrouterKey, setOpenrouterKey] = useState("");
  const [openrouterModel, setOpenrouterModel] = useState("openai/gpt-4.1-mini");
  const [credits, setCredits] = useState<{
    ahrefs: ApiCreditsResult;
    semrush: ApiCreditsResult;
    openrouter: ApiCreditsResult;
  } | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [checking, setChecking] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    api
      .getSettings()
      .then(({ data }) => {
        setSettings(data);
        setSharePercent(
          String(Math.round(data.qualification_thresholds.exception_us_share_min * 1000) / 10),
        );
        setOpenrouterModel(data.api_credentials?.openrouter.model ?? "openai/gpt-4.1-mini");
      })
      .catch(() => setError("Could not load settings. Is the backend running?"))
      .finally(() => setLoading(false));
  }, []);

  if (!can("settings")) {
    return <Alert tone="warn">Only an Admin can change qualification criteria.</Alert>;
  }

  if (loading) {
    return <p className="text-sm text-[var(--ink-soft)]">Loading…</p>;
  }

  if (!settings) {
    return <Alert>{error ?? "Settings could not be loaded."}</Alert>;
  }

  const thresholds = settings.qualification_thresholds;
  const creds = settings.api_credentials;

  function updateThreshold<K extends keyof QualificationThresholds>(
    key: K,
    value: QualificationThresholds[K],
  ) {
    setSaved(false);
    setSettings((current) =>
      current
        ? {
            ...current,
            qualification_thresholds: { ...current.qualification_thresholds, [key]: value },
          }
        : current,
    );
  }

  async function onSubmit(event: React.FormEvent) {
    event.preventDefault();
    if (!settings) return;

    const share = Number(sharePercent);
    if (!Number.isFinite(share) || share < 0 || share > 100) {
      setError("US share must be between 0 and 100.");
      return;
    }

    setSaving(true);
    setError(null);
    setSaved(false);

    const apiPayload: {
      ahrefs_api_key?: string;
      semrush_api_key?: string;
      openrouter_api_key?: string;
      openrouter_model?: string;
    } = {
      openrouter_model: openrouterModel.trim() || undefined,
    };
    if (ahrefsKey.trim() !== "") apiPayload.ahrefs_api_key = ahrefsKey.trim();
    if (semrushKey.trim() !== "") apiPayload.semrush_api_key = semrushKey.trim();
    if (openrouterKey.trim() !== "") apiPayload.openrouter_api_key = openrouterKey.trim();

    try {
      const { data } = await api.updateSettings({
        ...settings,
        qualification_thresholds: {
          ...settings.qualification_thresholds,
          exception_us_share_min: share / 100,
        },
        api_credentials: apiPayload,
      });
      setSettings(data);
      setSharePercent(
        String(Math.round(data.qualification_thresholds.exception_us_share_min * 1000) / 10),
      );
      setOpenrouterModel(data.api_credentials?.openrouter.model ?? openrouterModel);
      setAhrefsKey("");
      setSemrushKey("");
      setOpenrouterKey("");
      setSaved(true);
    } catch (err) {
      setError(
        err instanceof ApiError
          ? err.message
          : "Could not save settings. Is the backend running?",
      );
    } finally {
      setSaving(false);
    }
  }

  async function onCheckCredits() {
    setChecking(true);
    setError(null);
    try {
      const { data } = await api.checkApiCredits();
      setCredits(data);
    } catch (err) {
      setError(
        err instanceof ApiError ? err.message : "Could not check API credits.",
      );
    } finally {
      setChecking(false);
    }
  }

  return (
    <form onSubmit={onSubmit} className="space-y-6">
      <PageHeader
        title="Settings"
        description="These rules apply to new checks only. Past results keep the thresholds they were judged against."
      />

      {error && <Alert>{error}</Alert>}
      {saved && <Alert tone="success">Settings saved.</Alert>}

      <section className={`${panelClass} space-y-5 p-5 sm:p-6`}>
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 className="text-base font-semibold">API credentials</h2>
            <p className="mt-1 text-sm text-[var(--ink-soft)]">
              Stored in the database (overrides ENV). Leave a key blank to keep the current
              value. Keys are never shown in full.
            </p>
          </div>
          <button
            type="button"
            onClick={onCheckCredits}
            disabled={checking}
            className={secondaryBtnClass}
          >
            {checking ? "Checking…" : "Check API credits"}
          </button>
        </div>

        <div className="grid gap-4">
          <CredentialField
            label="Ahrefs API key"
            meta={creds?.ahrefs}
            value={ahrefsKey}
            onChange={setAhrefsKey}
            credit={credits?.ahrefs}
          />
          <CredentialField
            label="Semrush API key"
            meta={creds?.semrush}
            value={semrushKey}
            onChange={setSemrushKey}
            credit={credits?.semrush}
          />
          <CredentialField
            label="OpenRouter API key"
            meta={creds?.openrouter}
            value={openrouterKey}
            onChange={setOpenrouterKey}
            credit={credits?.openrouter}
          />
          <label className="block space-y-1.5 text-sm">
            <span className="font-medium">OpenRouter model</span>
            <input
              type="text"
              value={openrouterModel}
              onChange={(e) => {
                setSaved(false);
                setOpenrouterModel(e.target.value);
              }}
              className={monoFieldClass}
              placeholder="openai/gpt-4.1-mini"
            />
          </label>
        </div>
      </section>

      <section className={`${panelClass} space-y-5 p-5 sm:p-6`}>
        <div>
          <h2 className="text-base font-semibold">Qualification criteria</h2>
          <p className="mt-1 text-sm text-[var(--ink-soft)]">Core PASS thresholds.</p>
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          <label className="block space-y-1.5 text-sm">
            <span className="font-medium">Minimum Domain Rating (DR)</span>
            <input
              type="number"
              min={0}
              max={100}
              required
              value={thresholds.dr_min}
              onChange={(e) => updateThreshold("dr_min", Number(e.target.value))}
              className={monoFieldClass}
            />
          </label>

          <label className="block space-y-1.5 text-sm">
            <span className="font-medium">Minimum US organic traffic</span>
            <input
              type="number"
              min={0}
              required
              value={thresholds.us_traffic_min}
              onChange={(e) => updateThreshold("us_traffic_min", Number(e.target.value))}
              className={monoFieldClass}
            />
          </label>
        </div>
      </section>

      <section className={`${panelClass} space-y-5 p-5 sm:p-6`}>
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 className="text-base font-semibold">Low-DR exception</h2>
            <p className="mt-1 text-sm text-[var(--ink-soft)]">
              High-traffic domains below the DR minimum.
            </p>
          </div>
          <label className="flex items-center gap-2 text-sm">
            <input
              type="checkbox"
              checked={thresholds.low_dr_exception_enabled}
              onChange={(e) => updateThreshold("low_dr_exception_enabled", e.target.checked)}
              className="h-4 w-4 accent-[var(--accent)]"
            />
            Enabled
          </label>
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          <label className="block space-y-1.5 text-sm">
            <span className="font-medium">Minimum worldwide traffic</span>
            <input
              type="number"
              min={0}
              required
              disabled={!thresholds.low_dr_exception_enabled}
              value={thresholds.exception_worldwide_min}
              onChange={(e) =>
                updateThreshold("exception_worldwide_min", Number(e.target.value))
              }
              className={monoFieldClass}
            />
          </label>

          <label className="block space-y-1.5 text-sm">
            <span className="font-medium">Minimum US share (%)</span>
            <input
              type="number"
              min={0}
              max={100}
              step={0.1}
              required
              disabled={!thresholds.low_dr_exception_enabled}
              value={sharePercent}
              onChange={(e) => {
                setSaved(false);
                setSharePercent(e.target.value);
              }}
              className={monoFieldClass}
            />
          </label>

          <label className="block space-y-1.5 text-sm sm:col-span-2">
            <span className="font-medium">Result when the exception matches</span>
            <select
              disabled={!thresholds.low_dr_exception_enabled}
              value={thresholds.exception_result}
              onChange={(e) =>
                updateThreshold(
                  "exception_result",
                  e.target.value as QualificationThresholds["exception_result"],
                )
              }
              className={`${fieldClass} max-w-xs`}
            >
              <option value="review">REVIEW</option>
              <option value="pass">PASS</option>
              <option value="fail">FAIL</option>
            </select>
          </label>
        </div>
      </section>

      <section className={`${panelClass} space-y-4 p-5 sm:p-6`}>
        <div>
          <h2 className="text-base font-semibold">Restricted content categories</h2>
          <p className="mt-1 text-sm text-[var(--ink-soft)]">
            A domain fails immediately if an enabled category is found.
          </p>
        </div>
        <div className="grid gap-2 sm:grid-cols-2">
          {settings.restricted_categories.map((category) => (
            <label
              key={category.id}
              className="flex items-center gap-3 rounded-xl border border-[var(--rule)] bg-[var(--surface-2)]/40 px-3.5 py-3 text-sm"
            >
              <input
                type="checkbox"
                checked={category.enabled}
                onChange={(e) => {
                  setSaved(false);
                  setSettings((current) =>
                    current
                      ? {
                          ...current,
                          restricted_categories: current.restricted_categories.map((item) =>
                            item.id === category.id
                              ? { ...item, enabled: e.target.checked }
                              : item,
                          ),
                        }
                      : current,
                  );
                }}
                className="h-4 w-4 accent-[var(--accent)]"
              />
              {category.label}
            </label>
          ))}
        </div>
      </section>

      <button type="submit" disabled={saving} className={primaryBtnClass}>
        {saving ? "Saving…" : "Save settings"}
      </button>
    </form>
  );
}

function CredentialField({
  label,
  meta,
  value,
  onChange,
  credit,
}: {
  label: string;
  meta?: { configured: boolean; source: string | null; masked_key: string | null };
  value: string;
  onChange: (value: string) => void;
  credit?: ApiCreditsResult;
}) {
  return (
    <label className="block space-y-1.5 text-sm">
      <span className="font-medium">{label}</span>
      <input
        type="password"
        autoComplete="off"
        value={value}
        onChange={(e) => onChange(e.target.value)}
        placeholder={meta?.masked_key ?? "Paste key to set / replace"}
        className={monoFieldClass}
      />
      <span className="block text-xs text-[var(--ink-faint)]">
        {meta?.configured
          ? `Configured via ${meta.source}${meta.masked_key ? ` · ${meta.masked_key}` : ""}`
          : "Not configured"}
        {credit && (
          <>
            {" · "}
            <span className={credit.ok ? "text-[var(--pass)]" : "text-[var(--fail)]"}>
              {credit.message}
              {credit.detail ? ` (${credit.detail})` : ""}
            </span>
          </>
        )}
      </span>
    </label>
  );
}

export default function SettingsPage() {
  return (
    <RequireAuth>
      <SettingsForm />
    </RequireAuth>
  );
}
