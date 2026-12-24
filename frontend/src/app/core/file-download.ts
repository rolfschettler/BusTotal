import { HttpErrorResponse } from '@angular/common/http';
import { Observable, catchError, from, switchMap, throwError } from 'rxjs';

/** Datei im Browser speichern. PDFs und Bilder werden über `PrintPreviewService` angezeigt. */
export function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  a.click();
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

/**
 * Bei `responseType: 'blob'` kommt auch die Fehlermeldung des Servers als Blob an.
 * Macht daraus wieder lesbares JSON, damit `httpErrorText` den Grund nennen kann.
 */
export function readBlobError<T>(source: Observable<T>): Observable<T> {
  return source.pipe(
    catchError((err: unknown) => {
      if (!(err instanceof HttpErrorResponse) || !(err.error instanceof Blob)) {
        return throwError(() => err);
      }
      return from(err.error.text()).pipe(
        switchMap((body) => {
          let error: unknown = null;
          try {
            error = JSON.parse(body);
          } catch {
            // kein JSON (z. B. Fehlerseite eines Proxys)
          }
          return throwError(
            () =>
              new HttpErrorResponse({
                error,
                status: err.status,
                statusText: err.statusText,
                url: err.url ?? undefined,
              }),
          );
        }),
      );
    }),
  );
}
