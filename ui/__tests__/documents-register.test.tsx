import { describe, it, expect } from "vitest";
import type { ReactElement } from "react";
import { createElement } from "react";
import { render, screen, within } from "@testing-library/react";
import { PageContext } from "@pageflow/react";
import { AdminLayout } from "@pageflow/admin";
import Page from "../admin/Pages/Documents/Register";
import fixture from "../__fixtures__/documents-register.json";
import showFixture from "../__fixtures__/documents-show.json";

/**
 * Component test for `Documents/Register`.
 *
 * The props come from `__fixtures__/documents-register.json`, which was DUMPED by
 * running the real `SchoolDocumentsContract::listDocuments()` and the real
 * `DocumentPages::register()` against the migrated schema. A hand-written mock
 * would keep passing while the server renamed a field.
 *
 * `PageContext` is not optional: a Pageflow page reads through `usePage()`, which
 * throws on an empty context. The LAYOUT is applied too, so a shell that needs a
 * prop the server stopped sending would fail here and not in production.
 */
function renderPage(overrides: Record<string, unknown> = {}) {
  const props = { ...(fixture.props as Record<string, unknown>), ...overrides };
  const child = createElement(Page as never, props as never);
  const layout = (Page as unknown as { layout?: (node: unknown) => ReactElement }).layout;
  const tree = typeof layout === "function" ? layout(child) : <AdminLayout>{child}</AdminLayout>;

  return render(
    <PageContext.Provider value={{ ...fixture, props } as never}>{tree}</PageContext.Provider>,
  );
}

const props = fixture.props as {
  summary: { total: number; this_month: number; open: number; overdue: number };
  documents: Array<Record<string, unknown>>;
  paging: { hasNext: boolean; hasPrevious: boolean; page: number; pageCount: number };
};

describe("Documents/Register", () => {
  it("shows the four figures the office is judged on, each inside its own box", () => {
    renderPage();

    // Asserted INSIDE a labelled box: several figures are routinely the same
    // number, so a bare getByText("3") would match more than one of them and a
    // band wired to the wrong field would still pass.
    const pairs: Array<[string, number]> = [
      ["Au registre", props.summary!.total],
      ["Ce mois-ci", props.summary!.this_month],
      ["À traiter", props.summary!.open],
      ["En retard", props.summary!.overdue],
    ];

    for (const [label, value] of pairs) {
      const box = screen.getByRole("group", { name: label });
      expect(within(box).getByText(String(value))).toBeInTheDocument();
    }
  });

  it("lists every document the server sent, each linking to its own record", () => {
    renderPage();

    for (const row of props.documents) {
      // Once in the phone cards, once in the table: every link is checked.
      const links = screen.getAllByRole("link", { name: row.subject as string });
      expect(links.length).toBeGreaterThan(0);
      for (const link of links) {
        expect(link.getAttribute("href")).toBe(row.href);
      }
    }
  });

  it("does not render a note, a description, a contact or a path, because the list does not carry them", () => {
    renderPage();

    // The server side of this is asserted in DocumentPagesTest. Here it is the
    // page's side: the fixture's rows must lack these keys, and the page must
    // not reach for them from anywhere else.
    for (const row of props.documents) {
      for (const forbidden of ["description", "note", "party_contact", "recorded_by_name", "trash_reason", "stored_name", "path"]) {
        expect(Object.keys(row)).not.toContain(forbidden);
      }
    }

    expect(document.body.textContent).not.toContain("Pièces justificatives");
    expect(document.body.textContent).not.toContain("contact@example.org");
    expect(document.body.textContent).not.toContain("Relancer le secrétariat");
  });

  it("names a refusal and shows no figures, rather than a zeroed register that looks quiet", () => {
    renderPage({ summary: null, documents: [], refusal: "Le journal d’accès ne peut pas être écrit." });

    expect(screen.getByRole("alert")).toHaveTextContent("Le journal d’accès ne peut pas être écrit.");
    expect(screen.queryByRole("group", { name: "Au registre" })).toBeNull();
  });

  it("says why a list is empty: a filter that matched nothing, or a register with nothing in it", () => {
    renderPage({ documents: [], paging: { page: 1, perPage: 25, total: 0, pageCount: 1, hasPrevious: false, hasNext: false }, filters: { kind: "outgoing", view: "", q: "" } });
    expect(screen.getByText(/aucun document ne correspond/i)).toBeInTheDocument();
  });

  it("says a register with no filter and no rows is empty, not that a filter failed", () => {
    renderPage({ documents: [], paging: { page: 1, perPage: 25, total: 0, pageCount: 1, hasPrevious: false, hasNext: false }, filters: { kind: "", view: "", q: "" } });
    expect(screen.getByText(/le registre est vide/i)).toBeInTheDocument();
  });

  it("does not offer a next page the server says is not there", () => {
    renderPage();

    // The fixture is a single page. The control must be disabled, not merely
    // absent, so a keyboard user hears that it exists and is unavailable.
    expect(props.paging.hasNext).toBe(false);
    expect(screen.getByRole("button", { name: /suivant/i })).toBeDisabled();
  });
});
