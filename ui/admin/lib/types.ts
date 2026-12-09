// Mirrors the props `Infrastructure/Http/Pages/DocumentPages.php` builds, and
// the presenter's row (`Application/Support/DocumentPresenter.php`). A field the
// server stops sending reaches the page as `undefined`, with no type error to
// say so, so change this file in the same commit as the PHP.

/** The KPI strip, from the whole register rather than the page. Null when refused. */
export interface RegisterSummary {
  total: number;
  incoming: number;
  outgoing: number;
  this_month: number;
  open: number;
  unassigned: number;
  overdue: number;
  urgent: number;
  trashed: number;
}

/**
 * One line of the register. Deliberately narrow: no description, no note, no
 * party contact, no uploader, no file path. The single record carries those.
 */
export interface RegisterRow {
  document_id: string;
  reference: string;
  direction: "incoming" | "outgoing" | "internal" | (string & {});
  doc_type: string;
  subject: string;
  party_name: string;
  party_org: string;
  assigned_name: string;
  received_on: string;
  due_date: string | null;
  status: string;
  status_label: string;
  priority: "normale" | "importante" | "urgente" | (string & {});
  /** 0 or 1 — the server sends integers for flags */
  confidential: 0 | 1;
  redacted: 0 | 1;
  is_overdue: 0 | 1;
  file_count: number;
  /** route('documents.page.show') — the link to the single record */
  href: string;
}

export interface RegisterPaging {
  page: number;
  perPage: number;
  total: number;
  pageCount: number;
  hasPrevious: boolean;
  hasNext: boolean;
}

export interface RegisterFilters {
  kind: string;
  view: string;
  q: string;
}

export interface DocumentsRegisterProps {
  summary: RegisterSummary | null;
  documents: RegisterRow[];
  paging: RegisterPaging;
  filters: RegisterFilters;
  refusal: string | null;
}

/** The single record: the presenter's row, as the single-record read sends it. */
export interface DocumentDetail {
  document_id: string;
  reference: string;
  direction: string;
  doc_type: string;
  channel: string;
  subject: string;
  description: string | null;
  party_name: string;
  party_org: string;
  party_contact: string;
  department: string;
  assigned_to: string;
  assigned_name: string;
  doc_date: string | null;
  received_on: string;
  due_date: string | null;
  closed_at: string | null;
  priority: string;
  confidential: 0 | 1;
  status: string;
  status_label: string;
  requires_reply: 0 | 1;
  tags: string;
  note: string | null;
  recorded_by_name: string;
  record_state: "live" | "trashed";
  trashed_at: string | null;
  trash_reason: string | null;
  created_at: string;
  updated_at: string;
  is_overdue: 0 | 1;
  file_count: number;
  redacted: 0 | 1;
}

/** A scan on the document. Its `href` is an authorised route, never a path. */
export interface DocumentFile {
  file_id: string;
  original_name: string;
  mime: string;
  size_bytes: number;
  created_at: string;
  href: string;
}

/** One line of the access and change history. `detail` is '' when redacted. */
export interface HistoryLine {
  action: string;
  detail: string;
  from_value: string | null;
  to_value: string | null;
  actor_name: string;
  created_at: string;
}

export interface DocumentsShowProps {
  document: DocumentDetail | null;
  redacted: boolean;
  files: DocumentFile[];
  log: HistoryLine[];
  refusal: string | null;
  /** route('documents.page.register') — the way back */
  register_href: string;
}
