import type { DomainCheck, User } from "./types";

const BASE_URL =
  process.env.NEXT_PUBLIC_API_BASE_URL ?? "http://localhost:8000/api";

const TOKEN_KEY = "domain_checker_token";

export function getToken(): string | null {
  if (typeof window === "undefined") return null;
  return window.localStorage.getItem(TOKEN_KEY);
}

export function setToken(token: string) {
  window.localStorage.setItem(TOKEN_KEY, token);
}

export function clearToken() {
  window.localStorage.removeItem(TOKEN_KEY);
}

export class ApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly errors?: Record<string, string[]>,
  ) {
    super(message);
  }
}

async function request<T>(path: string, init: RequestInit = {}): Promise<T> {
  const token = getToken();

  const response = await fetch(`${BASE_URL}${path}`, {
    ...init,
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...init.headers,
    },
  });

  if (response.status === 204) {
    return undefined as T;
  }

  const body = await response.json().catch(() => null);

  if (!response.ok) {
    throw new ApiError(
      body?.message ?? `Request failed (${response.status})`,
      response.status,
      body?.errors,
    );
  }

  return body as T;
}

export interface Paginated<T> {
  data: T[];
  meta?: { current_page: number; last_page: number; total: number };
}

export const api = {
  async login(email: string, password: string) {
    return request<{ token: string; user: User }>("/auth/login", {
      method: "POST",
      body: JSON.stringify({ email, password }),
    });
  },

  async me() {
    return request<User>("/auth/me");
  },

  async logout() {
    return request<void>("/auth/logout", { method: "POST" });
  },

  async submitDomain(domain: string) {
    return request<{ data: DomainCheck }>("/domain-checks", {
      method: "POST",
      body: JSON.stringify({ domain }),
    });
  },

  async getCheck(id: number) {
    return request<{ data: DomainCheck }>(`/domain-checks/${id}`);
  },

  async listChecks(params: { verdict?: string; status?: string } = {}) {
    const query = new URLSearchParams(
      Object.entries(params).filter(([, v]) => Boolean(v)) as [string, string][],
    );
    const suffix = query.toString() ? `?${query}` : "";
    return request<Paginated<DomainCheck>>(`/domain-checks${suffix}`);
  },

  async reviewQueue() {
    return request<Paginated<DomainCheck>>("/review-queue");
  },

  async submitReview(id: number, decision: "approved" | "rejected", notes: string) {
    return request<{ data: DomainCheck }>(`/domain-checks/${id}/review`, {
      method: "POST",
      body: JSON.stringify({ decision, notes }),
    });
  },
};
