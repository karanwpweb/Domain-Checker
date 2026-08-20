export type Verdict = "pass" | "review" | "fail" | "error";

export type ContentStatus = "found" | "not_found" | "unclear";

export interface ContentAnalysis {
  status: ContentStatus;
  category: string | null;
  confidence: number | null;
  reason: string;
  evidence_refs: string[] | null;
  /** The site's actual subject matter, e.g. "Technology". Needs the AI classifier. */
  niche: string | null;
  niche_confidence: number | null;
  niche_reason: string | null;
  /** "rules" | "rules+ai" — whether the AI layer actually ran. */
  analysis_source: string | null;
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
  status: string;
  submitted_at: string | null;
  content_analysis?: ContentAnalysis | null;
  metrics?: Metrics | null;
  qualification?: Qualification | null;
  manual_review?: ManualReview | null;
}

export interface User {
  id: number;
  name: string;
  email: string;
  roles: string[];
}
