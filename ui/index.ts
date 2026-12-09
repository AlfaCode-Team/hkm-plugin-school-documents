// Public barrel for the school-documents UI — reachable from any surface as
// `@school-documents` once `hkm ui sync` has federated it.
//
// The PAGES are deliberately not exported: the admin surface globs
// `plugins/*/admin/Pages/**/*.tsx` and resolves them by component key, so an
// export here would be a second way to reach the same component and the two
// would drift. Types are what another surface can reuse.
export * from "./admin/lib/types";
