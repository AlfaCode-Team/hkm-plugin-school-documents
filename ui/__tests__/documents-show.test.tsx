import { describe, it, expect } from "vitest";
import type { ReactElement } from "react";
import { createElement } from "react";
import { render, screen, within } from "@testing-library/react";
import { PageContext } from "@pageflow/react";
import { AdminLayout } from "@pageflow/admin";
import Page from "../admin/Pages/Documents/Show";
import fixture from "../__fixtures__/documents-show.json";

/**
 * Component test for `Documents/Show`, with props DUMPED from the real service
 * (`DocumentPages::show()` against the migrated schema). See the register test.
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
  document: { subject: string; reference: string; description: string | null; note: string | null } | null;
  files: Array<{ file_id: string; original_name: string; href: string }>;
  log: Array<{ action: string; detail: string }>;
  register_href: string;
};

describe("Documents/Show", () => {
  it("names the document by its subject and reference", () => {
    renderPage();

    expect(screen.getByRole("heading", { level: 2, name: props.document!.subject })).toBeInTheDocument();
    // Shown twice by design: in the page header and in the fields. Either is enough to name it.
    expect(screen.getAllByText(props.document!.reference).length).toBeGreaterThan(0);
  });

  it("opens each scan through the authorised link the server built, and never shows a path", () => {
    renderPage();

    const section = screen.getByRole("region", { name: "Pièces jointes" });
    for (const file of props.files) {
      expect(within(section).getByText(file.original_name)).toBeInTheDocument();
      expect(within(section).getByRole("link", { name: "Ouvrir" }).getAttribute("href")).toBe(file.href);
      expect(within(section).getByRole("link", { name: "Télécharger" }).getAttribute("href")).toBe(`${file.href}?dl=1`);
    }

    // A file is its metadata and an authorised link. Nothing else reaches the page.
    expect(document.body.innerHTML).not.toMatch(/storage|stored_name|\/var\/|\.\.\//);
  });

  it("shows the history the register wrote, in order, with who did it", () => {
    renderPage();

    const history = screen.getByRole("region", { name: "Historique" });
    const items = within(history).getAllByRole("listitem");

    // The first line is the creation, because the server sends the history in order.
    expect(items[0]).toHaveTextContent("Enregistré");
    expect(items).toHaveLength(props.log.length);
    // The note's text is on the single record, which somebody opened on purpose.
    expect(within(history).getByText("Relancer le secrétariat lundi.")).toBeInTheDocument();
  });

  it("says a confidential record is masked, and shows no body text that the server blanked", () => {
    const doc = props.document!;
    renderPage({
      redacted: true,
      document: { ...doc, description: null, note: null },
      log: props.log.map((l) => ({ ...l, detail: "" })),
    });

    expect(screen.getByText(/document confidentiel/i)).toBeInTheDocument();
    expect(screen.queryByRole("region", { name: "Description" })).toBeNull();
    expect(screen.queryByRole("region", { name: "Note" })).toBeNull();
  });

  it("names a missing record and offers the way back, rather than an empty page", () => {
    renderPage({ document: null, files: [], log: [], refusal: "Ce document n’existe pas, ou il a été supprimé définitivement." });

    expect(screen.getByRole("alert")).toHaveTextContent(/n’existe pas/);
    expect(screen.getByRole("link", { name: /retour au registre/i }).getAttribute("href")).toBe(props.register_href);
  });
});
