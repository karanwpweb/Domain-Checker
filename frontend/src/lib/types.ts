export type Verdict = "pass" | "review" | "fail" | "error";

export type ContentStatus = "found" | "not_found" | "unclear";

export interface ContentAnalysis {
  status: ContentStatus;
  category: string | null;
  confidence: number | null;
  reason: string;
  evidence_refs: string[] | null;
  /** How much of the site was actually read, shown next to the verdict. */
  sitemap_urls_seen: number | null;
  article_pages_read: number | null;
  niche: string | null;
  /** Fixed taxonomy value the qualification rules key off, e.g. "software_development". */
  niche_category: string | null;
  niche_confidence: number | null;
  niche_reason: string | null;
  is_multi_topic: boolean;
  multi_topic_reason: string | null;
  analysis_source: "rules" | "rules+ai" | null;
  classifier_error: string | null;
}

export interface Metrics {
  dr: number | null;
  dr_source: string | null;
  worldwide_traffic: number | null;
  us_traffic: number | null;
  us_share: number | null;
  provider_status: Record<string, string> | null;
  errors: string[] | null;
}

export interface Qualification {
  automated_status: Verdict;
  reason: string;
  exception_triggered: boolean;
  thresholds_used: {
    dr_min?: number;
    us_traffic_min?: number;
    low_dr_exception_enabled?: boolean;
    exception_worldwide_min?: number;
    exception_us_share_min?: number;
    exception_result?: string;
  };
  ruleset_version: string;
}

export interface ManualReview {
  decision: "approved" | "rejected";
  notes: string | null;
  reviewer_id: number;
  reviewed_at: string;
}

export interface DomainCheck {
  id: number;
  domain: string | null;
  raw_input: string;
  bulk_job_id?: number | null;
  status: string;
  submitted_at: string | null;
  content_analysis?: ContentAnalysis | null;
  metrics?: Metrics | null;
  qualification?: Qualification | null;
  manual_review?: ManualReview | null;
}

export interface BulkJobCounts {
  total: number;
  queued: number;
  processing: number;
  completed: number;
  failed: number;
  cancelled: number;
  pass: number;
  review: number;
  fail: number;
  error: number;
}

export interface BulkJob {
  id: number;
  filename: string;
  status: string;
  counts: BulkJobCounts | null;
  summary: {
    invalid?: { raw: string; reason: string }[];
    duplicates?: string[];
    over_cap?: boolean;
    max_domains?: number;
  } | null;
  cancelled_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface User {
  id: number;
  name: string;
  email: string;
  roles: string[];
}

export interface QualificationThresholds {
  dr_min: number;
  us_traffic_min: number;
  low_dr_exception_enabled: boolean;
  exception_worldwide_min: number;
  exception_us_share_min: number;
  exception_result: "pass" | "review" | "fail";
  /** Approved niches pass at a lower DR floor; 0 means DR is ignored for them. */
  approved_niche_enabled: boolean;
  approved_niche_categories: string[];
  approved_niche_dr_min: number;
  /** Reject sites publishing across unrelated industries (guest-post farms). */
  reject_multi_topic: boolean;
}

export interface NicheCategoryOption {
  value: string;
  label: string;
}

export type TermType = "keyword" | "phrase" | "url_pattern" | "exclusion";

export interface RestrictedTerm {
  id: number;
  term: string;
  type: TermType;
}

/** A restricted category with its editable match terms. */
export interface ManagedRestrictedCategory {
  id: number;
  slug: string;
  label: string;
  enabled: boolean;
  terms: RestrictedTerm[];
}

export interface RestrictedCategorySetting {
  id: number;
  slug: string;
  label: string;
  enabled: boolean;
}

export interface ApiCredentialStatus {
  configured: boolean;
  source: "settings" | "env" | null;
  masked_key: string | null;
  model?: string;
}

export interface ApiCreditsResult {
  ok: boolean;
  message: string;
  detail?: string | null;
  units_remaining?: number;
  usage?: number | null;
  limit_remaining?: number | null;
}

export interface AppSettings {
  qualification_thresholds: QualificationThresholds;
  niche_categories?: NicheCategoryOption[];
  restricted_categories: RestrictedCategorySetting[];
  api_credentials?: {
    ahrefs: ApiCredentialStatus;
    semrush: ApiCredentialStatus;
    claude: ApiCredentialStatus;
  };
}

