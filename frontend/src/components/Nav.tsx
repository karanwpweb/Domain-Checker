"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useAuth } from "@/lib/auth-context";
import { secondaryBtnClass } from "./ui";

const LINKS = [
  { href: "/check", label: "Check" },
  { href: "/history", label: "History" },
  { href: "/review", label: "Review" },
  { href: "/settings", label: "Settings", adminOnly: true },
] as const;

export function Nav() {
  const { user, logout, can } = useAuth();
  const pathname = usePathname();

  if (!user) return null;

  return (
    <header className="sticky top-0 z-20 border-b border-[var(--rule)] bg-[color-mix(in_srgb,var(--surface)_88%,transparent)] backdrop-blur-xl">
      <div className="mx-auto flex w-full max-w-6xl flex-wrap items-center gap-x-6 gap-y-3 px-4 py-3.5 sm:px-6">
        <Link href="/check" className="group flex items-center gap-2.5">
          <span className="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-[var(--accent)] text-xs font-bold tracking-tight text-white dark:text-[#042f2e]">
            DC
          </span>
          <span className="text-sm font-semibold tracking-tight text-[var(--foreground)]">
            Domain Checker
          </span>
        </Link>

        <nav className="flex flex-wrap gap-1 text-sm">
          {LINKS.filter((link) => !("adminOnly" in link && link.adminOnly) || can("settings")).map(
            (link) => {
              const active = pathname === link.href;
              return (
                <Link
                  key={link.href}
                  href={link.href}
                  className={`rounded-lg px-3 py-1.5 transition ${
                    active
                      ? "bg-[var(--accent-soft)] font-medium text-[var(--accent-strong)]"
                      : "text-[var(--ink-soft)] hover:bg-[var(--surface-2)] hover:text-[var(--foreground)]"
                  }`}
                >
                  {link.label}
                </Link>
              );
            },
          )}
        </nav>

        <div className="ml-auto flex items-center gap-3 text-sm">
          <div className="hidden text-right sm:block">
            <p className="font-medium text-[var(--foreground)]">{user.name}</p>
            {user.roles.length > 0 && (
              <p className="text-xs text-[var(--ink-faint)]">{user.roles.join(", ")}</p>
            )}
          </div>
          <button onClick={() => logout()} className={secondaryBtnClass}>
            Sign out
          </button>
        </div>
      </div>
    </header>
  );
}
