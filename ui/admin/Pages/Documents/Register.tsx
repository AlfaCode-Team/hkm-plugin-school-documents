import type { ReactNode } from "react";
import { useState } from "react";
import { router } from "@pageflow/react";
import { AdminLayout, useSetPageHeader } from "@pageflow/admin";
import { Badge } from "@ui/badge";
import { Button } from "@ui/button";
import { Input } from "@ui/input";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@ui/select";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@ui/table";
import { ChevronLeft, ChevronRight, Search } from "lucide-react";
import type { DocumentsRegisterProps, RegisterRow } from "../../lib/types";
import { formatDay } from "../../lib/format";

/**
 * "Documents/Register" — the document register, read-only.
 *
 * THE URL IS THE STATE. The search, the direction, the view and the page number
 * are query parameters the SERVER applies (DocumentFlowController::register),
 * so a filtered link can be shared and the back button goes where it should.
 *
 * READ-ONLY, AND SAYS SO. Registering, changing, assigning and binning a letter
 * are on the JSON API (/api/documents) and are not on this page yet. No control
 * here writes, so nobody is shown a button that does nothing.
 *
 * THE LIST IS NARROW ON PURPOSE. A line carries the reference, the subject, who
 * it is from, and the dates. The description, the notes, the party's contact
 * and the uploader are on the single record, which somebody opens deliberately.
 */

/** Radix Select cannot take an empty value, so "all" stands for "not filtered". */
const ALL = "all";

const KIND_LABEL: Record<string, string> = {
  [ALL]: "Tous les sens",
  incoming: "Entrants",
  outgoing: "Sortants",
  internal: "Internes",
};

const VIEW_LABEL: Record<string, string> = {
  [ALL]: "Tous les états",
  open: "À traiter",
  overdue: "En retard",
  unassigned: "Non attribués",
  urgent: "Urgents",
};

const DIRECTION_LABEL: Record<string, string> = {
  incoming: "Entrant",
  outgoing: "Sortant",
  internal: "Interne",
};

export default function DocumentsRegister({ summary, documents, paging, filters, refusal }: DocumentsRegisterProps) {
  const [search, setSearch] = useState(filters.q);

  useSetPageHeader(
    {
      title: "Registre des documents",
      description: "Courriers, factures et circulaires, entrants et sortants.",
    },
    [],
  );

  /**
   * Navigate with a changed query. Anything not named keeps its current value,
   * and a change of filter returns to page 1 — the page a narrower list asked
   * for may not exist.
   */
  function go(next: { kind?: string; view?: string; q?: string; page?: number }) {
    const state = { kind: filters.kind, view: filters.view, q: filters.q, page: 1, ...next };
    const query: Record<string, string> = {};

    for (const [key, value] of Object.entries(state)) {
      // Defaults are left OUT of the URL, so the address bar shows only what narrows the list.
      if (value === "" || value === 1) continue;
      query[key] = String(value);
    }

    router.get(window.location.pathname, query, { preserveScroll: true });
  }

  const narrowed = filters.kind !== "" || filters.view !== "" || filters.q !== "";

  return (
    <div className="space-y-6">
      {summary !== null && (
        <section aria-label="Chiffres clés" className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          <Kpi label="Au registre" value={summary.total} />
          <Kpi label="Ce mois-ci" value={summary.this_month} />
          <Kpi label="À traiter" value={summary.open} />
          <Kpi label="En retard" value={summary.overdue} />
        </section>
      )}

      {refusal !== null && (
        <div role="alert" className="rounded-md border border-destructive/40 p-4 text-sm">
          {refusal}
        </div>
      )}

      {refusal === null && (
        <>
          <section aria-label="Recherche et filtres" className="flex flex-col gap-3 md:flex-row md:items-center">
            <form
              className="relative flex-1"
              onSubmit={(event) => {
                event.preventDefault();
                go({ q: search.trim() });
              }}
            >
              <Search aria-hidden className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
              <Input
                value={search}
                onChange={(event) => setSearch(event.target.value)}
                placeholder="Objet, référence, expéditeur…"
                aria-label="Rechercher dans le registre"
                className="pl-9"
              />
            </form>

            <Select value={filters.kind || ALL} onValueChange={(value) => go({ kind: value === ALL ? "" : value })}>
              <SelectTrigger className="md:w-44" aria-label="Filtrer par sens">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {Object.entries(KIND_LABEL).map(([value, label]) => (
                  <SelectItem key={value} value={value}>
                    {label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>

            <Select value={filters.view || ALL} onValueChange={(value) => go({ view: value === ALL ? "" : value })}>
              <SelectTrigger className="md:w-44" aria-label="Filtrer par état">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {Object.entries(VIEW_LABEL).map(([value, label]) => (
                  <SelectItem key={value} value={value}>
                    {label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </section>

          {documents.length === 0 ? (
            <p className="rounded-md border p-6 text-center text-sm text-muted-foreground">
              {narrowed ? "Aucun document ne correspond à ces filtres." : "Le registre est vide."}
            </p>
          ) : (
            <>
              <ul aria-label="Documents" className="space-y-3 md:hidden">
                {documents.map((row) => (
                  <li key={row.document_id} className="rounded-md border p-4">
                    <RowSubject row={row} />
                    <p className="text-sm text-muted-foreground">
                      {row.reference} · {row.party_name || "—"}
                    </p>
                    <div className="mt-2 flex flex-wrap items-center gap-2">
                      <RowBadges row={row} />
                    </div>
                  </li>
                ))}
              </ul>

              <div className="hidden md:block">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Référence</TableHead>
                      <TableHead>Objet</TableHead>
                      <TableHead>Sens</TableHead>
                      <TableHead>Expéditeur</TableHead>
                      <TableHead>Reçu le</TableHead>
                      <TableHead>Échéance</TableHead>
                      <TableHead>État</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {documents.map((row) => (
                      <TableRow key={row.document_id}>
                        <TableCell className="font-mono text-xs">{row.reference}</TableCell>
                        <TableCell>
                          <RowSubject row={row} />
                        </TableCell>
                        <TableCell>{DIRECTION_LABEL[row.direction] ?? row.direction}</TableCell>
                        <TableCell>{row.party_name || "—"}</TableCell>
                        <TableCell>{formatDay(row.received_on)}</TableCell>
                        <TableCell>{formatDay(row.due_date)}</TableCell>
                        <TableCell>
                          <div className="flex flex-wrap gap-2">
                            <RowBadges row={row} />
                          </div>
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </div>
            </>
          )}

          <nav className="flex items-center justify-between" aria-label="Pagination">
            <Button variant="outline" size="sm" disabled={!paging.hasPrevious} onClick={() => go({ page: paging.page - 1 })}>
              <ChevronLeft className="size-4" />
              Précédent
            </Button>
            <p className="text-sm text-muted-foreground">
              Page {paging.page} sur {paging.pageCount} · {paging.total} document{paging.total > 1 ? "s" : ""}
            </p>
            <Button variant="outline" size="sm" disabled={!paging.hasNext} onClick={() => go({ page: paging.page + 1 })}>
              Suivant
              <ChevronRight className="size-4" />
            </Button>
          </nav>
        </>
      )}
    </div>
  );
}

DocumentsRegister.layout = (page: ReactNode) => <AdminLayout>{page}</AdminLayout>;

function RowSubject({ row }: { row: RegisterRow }) {
  return (
    <a href={row.href} className="font-medium underline-offset-4 hover:underline">
      {row.subject}
    </a>
  );
}

function RowBadges({ row }: { row: RegisterRow }) {
  return (
    <>
      <Badge variant="secondary">{row.status_label}</Badge>
      {row.is_overdue === 1 && <Badge variant="destructive">En retard</Badge>}
      {row.confidential === 1 && <Badge variant="outline">Confidentiel</Badge>}
      {row.file_count > 0 && <Badge variant="outline">{row.file_count} pièce{row.file_count > 1 ? "s" : ""}</Badge>}
    </>
  );
}

function Kpi({ label, value }: { label: string; value: number }) {
  return (
    <div role="group" aria-label={label} className="rounded-md border p-4">
      <p className="text-2xl font-semibold tabular-nums">{value}</p>
      <p className="text-sm text-muted-foreground">{label}</p>
    </div>
  );
}
