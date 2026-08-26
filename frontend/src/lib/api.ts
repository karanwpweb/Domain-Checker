import type {
  AppSettings,
  ApiCreditsResult,
  BulkJob,
  DomainCheck,
  ManagedRestrictedCategory,
  TermType,
  User,
} from "./types";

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
  const headers = new Headers(init.headers);
  headers.set("Accept", "application/json");
  if (token) headers.set("Authorization", `Bearer ${token}`);

  const isFormData = typeof FormData !== "undefined" && init.body instanceof FormData;
  if (!isFormData && !headers.has("Content-Type") && init.body) {
    headers.set("Content-Type", "application/json");
  }

  const response = await fetch(`${BASE_URL}${path}`, {
    ...init,
    headers,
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

  async getSettings() {
    return request<{ data: AppSettings }>("/settings");
  },

  // api_credentials is asymmetric: reads return masked statuses, writes send raw keys.
  // Omit the read shape so the write shape is not intersected against it.
  async updateSettings(settings: Omit<AppSettings, "api_credentials"> & {
    api_credentials?: {
      ahrefs_api_key?: string | null;
      semrush_api_key?: string | null;
      claude_api_key?: string | null;
      claude_model?: string | null;
    };
  }) {
    return request<{ data: AppSettings }>("/settings", {
      method: "PUT",
      body: JSON.stringify(settings),
    });
  },

  async listRestrictedCategories() {
    return request<{ data: ManagedRestrictedCategory[] }>("/restricted-categories");
  },

  async createRestrictedCategory(label: string) {
    return request<{ data: ManagedRestrictedCategory[] }>("/restricted-categories", {
      method: "POST",
      body: JSON.stringify({ label }),
    });
  },

  async updateRestrictedCategory(
    id: number,
    changes: { label?: string; enabled?: boolean },
  ) {
    return request<{ data: ManagedRestrictedCategory[] }>(`/restricted-categories/${id}`, {
      method: "PATCH",
      body: JSON.stringify(changes),
    });
  },

  async deleteRestrictedCategory(id: number) {
    return request<{ data: ManagedRestrictedCategory[] }>(`/restricted-categories/${id}`, {
      method: "DELETE",
    });
  },

  async addRestrictedTerm(categoryId: number, term: string, type: TermType) {
    return request<{ data: ManagedRestrictedCategory[] }>(
      `/restricted-categories/${categoryId}/terms`,
      { method: "POST", body: JSON.stringify({ term, type }) },
    );
  },

  async deleteRestrictedTerm(termId: number) {
    return request<{ data: ManagedRestrictedCategory[] }>(`/restricted-terms/${termId}`, {
      method: "DELETE",
    });
  },

  async checkApiCredits() {
    return request<{
      data: {
        ahrefs: ApiCreditsResult;
        semrush: ApiCreditsResult;
        claude: ApiCreditsResult;
      };
    }>("/settings/api-credits", { method: "POST" });
  },

  sampleBulkUrl() {
    return `${BASE_URL}/bulk-jobs/sample`;
  },

  async listBulkJobs() {
    return request<Paginated<BulkJob>>("/bulk-jobs");
  },

  async getBulkJob(id: number) {
    return request<{
      data: BulkJob;
      domain_checks: Paginated<DomainCheck>;
    }>(`/bulk-jobs/${id}`);
  },

  async createBulkFromPaste(domains: string) {
    return request<{ data: BulkJob }>("/bulk-jobs", {
      method: "POST",
      body: JSON.stringify({ domains }),
    });
  },

  async createBulkFromFile(file: File) {
    const form = new FormData();
    form.append("file", file);
    return request<{ data: BulkJob }>("/bulk-jobs", {
      method: "POST",
      body: form,
    });
  },

  async cancelBulkJob(id: number) {
    return request<{ data: BulkJob }>(`/bulk-jobs/${id}/cancel`, {
      method: "POST",
    });
  },
};
