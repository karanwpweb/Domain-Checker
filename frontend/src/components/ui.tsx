import type { ReactNode } from "react";

export const fieldClass =
  "w-full rounded-xl border border-[var(--rule)] bg-[var(--surface)] px-3.5 py-2.5 text-sm text-[var(--foreground)] outline-none transition placeholder:text-[var(--ink-faint)] focus:border-[var(--accent)] focus:ring-4 focus:ring-[color-mix(in_srgb,var(--accent)_18%,transparent)] disabled:cursor-not-allowed disabled:opacity-50";

export const monoFieldClass = `${fieldClass} font-mono`;

export const primaryBtnClass =
  "inline-flex items-center justify-center rounded-xl bg-[var(--accent)] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-[var(--accent-strong)] disabled:cursor-not-allowed disabled:opacity-60 dark:text-[#042f2e]";

export const secondaryBtnClass =
  "inline-flex items-center justify-center rounded-xl border border-[var(--rule)] bg-[var(--surface)] px-3 py-2 text-sm font-medium text-[var(--foreground)] transition hover:bg-[var(--surface-2)] disabled:cursor-not-allowed disabled:opacity-60";

export const successBtnClass =
  "inline-flex items-center justify-center rounded-xl bg-[var(--pass)] px-4 py-2 text-sm font-semibold text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-60";

export const dangerBtnClass =
  "inline-flex items-center justify-center rounded-xl bg-[var(--fail)] px-4 py-2 text-sm font-semibold text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-60";

export const panelClass =
  "rounded-2xl border border-[var(--rule)] bg-[var(--surface)] shadow-[var(--shadow)]";

export function PageHeader({
  title,
  description,
  action,
}: {
  title: string;
  description?: string;
  action?: ReactNode;
}) {
  return (
    <div className="mb-8 flex flex-wrap items-end justify-between gap-4">
      <div className="max-w-2xl">
        <h1 className="text-3xl font-semibold tracking-tight text-[var(--foreground)]">
          {title}
        </h1>
        {description && (
          <p className="mt-2 text-sm leading-relaxed text-[var(--ink-soft)]">{description}</p>
        )}
      </div>
      {action}
    </div>
  );
}

export function Alert({
  tone = "error",
  children,
}: {
  tone?: "error" | "success" | "warn" | "info";
  children: ReactNode;
}) {
  const styles = {
    error: "border-[color-mix(in_srgb,var(--fail)_35%,var(--rule))] bg-[var(--fail-bg)] text-[var(--fail)]",
    success:
      "border-[color-mix(in_srgb,var(--pass)_35%,var(--rule))] bg-[var(--pass-bg)] text-[var(--pass)]",
    warn: "border-[color-mix(in_srgb,var(--warn)_35%,var(--rule))] bg-[var(--warn-bg)] text-[var(--warn)]",
    info: "border-[var(--rule)] bg-[var(--surface-2)] text-[var(--ink-soft)]",
  } as const;

  return (
    <p className={`rounded-xl border px-3.5 py-2.5 text-sm ${styles[tone]}`}>{children}</p>
  );
}

export function EmptyState({ children }: { children: ReactNode }) {
  return (
    <div className={`${panelClass} px-5 py-10 text-center text-sm text-[var(--ink-soft)]`}>
      {children}
    </div>
  );
}
