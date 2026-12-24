/**
 * Regeln für die Sicherung auf einen PC (docs/DATENSICHERUNG.md, Abschnitt 3), ohne Zugriff auf Ordner oder Server.
 *
 *   <Ordner>/sicherung.json                     Kennung: zu welcher Firma der Ordner gehört
 *   <Ordner>/versionen/2026-12-19_143005/       datenbank.zip und dokumente.json
 *   <Ordner>/dokumente/…--a1b2c3d4.pdf          jedes Dokument einmal, für alle Versionen gemeinsam
 *
 * Eine Version ist erst vollständig, wenn ihre `dokumente.json` geschrieben ist (immer zuletzt).
 */

export const MAX_VERSIONS = 7;
export const MAX_AGE_DAYS = 90;

/** Dokument im Bestand des Servers (DocumentStore::inventory). */
export interface ServerDocument {
  /** `belege/<id>.pdf`, `e-rechnungen/<id>.xml` oder `logos/logo-….png` */
  path: string;
  size: number;
  sha256: string;
  /** z. B. „Rechnung RE-2027-00012“ */
  name: string;
  /** Laut Datenbank vorhanden, die Datei fehlt aber auf dem Server. */
  missing: boolean;
}

/** Dokument in einer Version. */
export interface VersionDocument {
  path: string;
  size: number;
  sha256: string;
  name: string;
  /** War weder auf dem Server noch im Ordner verfügbar. */
  missing?: boolean;
}

/** Inhalt von `dokumente.json`. */
export interface VersionFile {
  format: 1;
  created_at: string;
  documents: VersionDocument[];
}

/** Vollständige Version im Ordner. */
export interface Version extends VersionFile {
  /** Name des Unterordners */
  dir: string;
}

const pad = (n: number, length = 2): string => String(n).padStart(length, '0');

/** Unterordner einer neuen Version, Ortszeit des PCs: „2026-12-19_143005“ */
export function versionDir(now: Date): string {
  const day = `${pad(now.getFullYear(), 4)}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
  return `${day}_${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}`;
}

export const isVersionDir = (name: string): boolean => /^\d{4}-\d{2}-\d{2}_\d{6}$/.test(name);

/** Datei eines Dokuments im gemeinsamen Ordner. Der Anfang der Prüfsumme unterscheidet gleichnamige Dokumente. */
export function poolName(doc: Pick<VersionDocument, 'path' | 'sha256'>): string {
  const file = doc.path.slice(doc.path.lastIndexOf('/') + 1);
  const dot = file.lastIndexOf('.');
  const [base, extension] = dot > 0 ? [file.slice(0, dot), file.slice(dot)] : [file, ''];
  return `${base}--${doc.sha256.slice(0, 8)}${extension}`;
}

/** Von der App angelegt? Alles andere im Ordner wird nie angefasst. */
export const isPoolName = (name: string): boolean => /--[0-9a-f]{8}(\.[A-Za-z0-9]+)?$/.test(name);

const DAY = 24 * 60 * 60 * 1000;

/**
 * Welche Versionen bleiben, neueste zuerst: je Tag die neueste, höchstens 7, höchstens 90 Tage alt.
 * Die neueste bleibt immer.
 */
export function keptVersions<T extends Pick<Version, 'dir' | 'created_at'>>(
  versions: readonly T[],
  now: Date,
): T[] {
  const newestFirst = [...versions].sort((a, b) => b.dir.localeCompare(a.dir));
  const days = new Set<string>();
  return newestFirst
    .filter((v, i) => {
      const day = v.dir.slice(0, 10);
      if (days.has(day)) return false;
      days.add(day);
      return i === 0 || now.getTime() - Date.parse(v.created_at) <= MAX_AGE_DAYS * DAY;
    })
    .slice(0, MAX_VERSIONS);
}

/** Welche Versionen eine neue Sicherung verdrängt. */
export function replacedVersions<T extends Pick<Version, 'dir' | 'created_at'>>(
  versions: readonly T[],
  now: Date,
): T[] {
  const next = { dir: versionDir(now), created_at: now.toISOString() };
  const kept = new Set(keptVersions([next, ...versions], now).map((v) => v.dir));
  return versions.filter((v) => !kept.has(v.dir));
}

/** Dateien im gemeinsamen Ordner, die keine der Versionen mehr braucht. */
export function unusedFiles(
  files: Iterable<string>,
  versions: readonly Pick<Version, 'documents'>[],
): string[] {
  const used = new Set(versions.flatMap((v) => v.documents.map(poolName)));
  return [...files].filter((name) => isPoolName(name) && !used.has(name));
}

/** So viele Dokumente der letzten Version kennt der Server nicht mehr. */
export function droppedDocuments(
  previous: Pick<Version, 'documents'> | undefined,
  now: readonly ServerDocument[],
): number {
  const known = new Set(now.map(poolName));
  return previous?.documents.filter((d) => !known.has(poolName(d))).length ?? 0;
}

/** Auffällig viele: Der Server könnte eine falsche oder leere Datenbank haben. */
export function isSuspicious(dropped: number, previousCount: number): boolean {
  return dropped > 20 || (dropped > 0 && dropped > previousCount * 0.05);
}
