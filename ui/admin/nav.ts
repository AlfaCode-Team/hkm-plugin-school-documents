import { FileText } from "lucide-react";
import { registerFeature, registerModule } from "@pageflow/admin";

/**
 * The document register's place in the admin sidebar. Registered as a FEATURE
 * as well as a module, so a school can switch the section off and the nav does
 * not show a section whose pages answer 403.
 */
registerFeature({
  id: "documents",
  label: "Registre des documents",
  description: "Courriers, factures et circulaires, entrants et sortants, avec leurs pièces jointes",
});

registerModule({
  id: "documents",
  sectionLabel: "Documents",
  order: 60,
  features: ["documents"],
  items: [
    {
      id: "documents",
      label: "Registre",
      icon: FileText,
      path: "/documents",
      parentPath: "/documents",
    },
  ],
});
