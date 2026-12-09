import type { ReactNode } from "react";
import { AdminLayout, useSetPageHeader } from "@pageflow/admin";
import { Badge } from "@ui/badge";
import type { DocumentFile, DocumentsShowProps, HistoryLine } from "../../lib/types";
import { formatMoment, formatDay, formatSize } from "../../lib/format";

/**
 * "Documents/Show" — one document: its fields, its scans and its history.
 *
 * READ-ONLY. The history is what the register did to this document, and who
 * did it. A scan is opened through the route the server built for it, and that
 * route authorises the read and writes the access-log line first, so the link
 * is only ever a way to ask.
 *
 * Nothing here is a path. A file is its metadata and an `href`, and the `href`
 * names a route and an opaque id.
 */

/** The action words the register writes to the history (DocumentLoggedDomainEvent). */
const ACTION_LABEL: Record<string, string> = {
  created: "Enregistré",
  status: "Statut modifié",
  assigned: "Attribué",
  note: "Note",
  trashed: "Mis à la corbeille",
  restored: "Restauré",
  purged: "Supprimé définitivement",
  file: "Pièce jointe",
  read: "Pièce consultée",
};

export default function DocumentsShow({ document: doc, redacted, files, log, refusal, register_href }: DocumentsShowProps) {
  useSetPageHeader(
    {
      title: doc?.reference ?? "Document",
      description: doc?.subject ?? "Le document demandé n’est pas accessible.",
    },
    [doc?.document_id],
  );

  return (
    <div className="space-y-6">
      <a href={register_href} className="text-sm text-muted-foreground underline-offset-4 hover:underline">
        ← Retour au registre
      </a>

      {refusal !== null && (
        <div role="alert" className="rounded-md border border-destructive/40 p-4 text-sm">
          {refusal}
        </div>
      )}

      {doc !== null && (
        <>
          <section aria-label="Identification" className="space-y-3">
            <div className="flex flex-wrap items-center gap-2">
              <h2 className="text-xl font-semibold">{doc.subject}</h2>
              <Badge variant="secondary">{doc.status_label}</Badge>
              {doc.is_overdue === 1 && <Badge variant="destructive">En retard</Badge>}
              {doc.confidential === 1 && <Badge variant="outline">Confidentiel</Badge>}
              {doc.record_state === "trashed" && <Badge variant="destructive">Dans la corbeille</Badge>}
            </div>

            {redacted && (
              <p className="rounded-md border p-3 text-sm text-muted-foreground">
                Document confidentiel : le contenu, les notes et les pièces jointes sont masqués pour votre rôle.
              </p>
            )}
          </section>

          <section aria-label="Informations" className="grid grid-cols-1 gap-x-6 gap-y-3 rounded-md border p-4 sm:grid-cols-2">
            <Field label="Référence" value={doc.reference} mono />
            <Field label="Type" value={doc.doc_type} />
            <Field label="Sens" value={directionOf(doc.direction)} />
            <Field label="Canal" value={doc.channel} />
            <Field label="Expéditeur" value={doc.party_name} />
            <Field label="Organisme" value={doc.party_org} />
            <Field label="Reçu le" value={formatDay(doc.received_on)} />
            <Field label="Échéance" value={formatDay(doc.due_date)} />
            <Field label="Priorité" value={doc.priority} />
            <Field label="Assigné à" value={doc.assigned_name || "Non attribué"} />
          </section>

          {doc.description !== null && doc.description !== "" && (
            <section aria-label="Description" className="space-y-2">
              <h3 className="text-sm font-medium">Description</h3>
              <p className="whitespace-pre-line text-sm">{doc.description}</p>
            </section>
          )}

          {doc.note !== null && doc.note !== "" && (
            <section aria-label="Note" className="space-y-2">
              <h3 className="text-sm font-medium">Note</h3>
              <p className="whitespace-pre-line text-sm">{doc.note}</p>
            </section>
          )}

          <section aria-label="Pièces jointes" className="space-y-2">
            <h3 className="text-sm font-medium">Pièces jointes</h3>
            {files.length === 0 ? (
              <p className="text-sm text-muted-foreground">Aucune pièce jointe.</p>
            ) : (
              <ul className="divide-y rounded-md border">
                {files.map((file) => (
                  <FileRow key={file.file_id} file={file} />
                ))}
              </ul>
            )}
          </section>

          <section aria-label="Historique" className="space-y-2">
            <h3 className="text-sm font-medium">Historique</h3>
            {log.length === 0 ? (
              <p className="text-sm text-muted-foreground">Aucune entrée.</p>
            ) : (
              <ol className="space-y-3 border-l pl-4">
                {log.map((line, index) => (
                  <HistoryItem key={`${line.created_at}-${index}`} line={line} />
                ))}
              </ol>
            )}
          </section>
        </>
      )}
    </div>
  );
}

DocumentsShow.layout = (page: ReactNode) => <AdminLayout>{page}</AdminLayout>;

function FileRow({ file }: { file: DocumentFile }) {
  return (
    <li className="flex flex-wrap items-center justify-between gap-3 p-3">
      <div className="min-w-0">
        <p className="truncate text-sm font-medium">{file.original_name}</p>
        <p className="text-xs text-muted-foreground">
          {formatSize(file.size_bytes)} · {formatMoment(file.created_at)}
        </p>
      </div>
      <div className="flex gap-4 text-sm">
        <a href={file.href} target="_blank" rel="noreferrer" className="underline-offset-4 hover:underline">
          Ouvrir
        </a>
        <a href={`${file.href}?dl=1`} className="underline-offset-4 hover:underline">
          Télécharger
        </a>
      </div>
    </li>
  );
}

function HistoryItem({ line }: { line: HistoryLine }) {
  const action = ACTION_LABEL[line.action] ?? line.action;

  return (
    <li className="text-sm">
      <p className="font-medium">
        {action}
        <span className="font-normal text-muted-foreground"> · {line.actor_name || "—"}</span>
      </p>
      {line.detail !== "" && <p className="text-muted-foreground">{line.detail}</p>}
      <p className="text-xs text-muted-foreground">{formatMoment(line.created_at)}</p>
    </li>
  );
}

function Field({ label, value, mono = false }: { label: string; value: string; mono?: boolean }) {
  return (
    <div>
      <dt className="text-xs text-muted-foreground">{label}</dt>
      <dd className={mono ? "font-mono text-sm" : "text-sm"}>{value || "—"}</dd>
    </div>
  );
}

function directionOf(value: string): string {
  return { incoming: "Entrant", outgoing: "Sortant", internal: "Interne" }[value] ?? value;
}
