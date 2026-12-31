import { Injectable } from '@angular/core';
import { ActivatedRouteSnapshot, BaseRouteReuseStrategy } from '@angular/router';

/**
 * Von einem Datensatz direkt zum nächsten derselben Art (Suche oben, „Bus 2 rückerfassen“): Angular würde die offene Seite
 * weiterverwenden, und unter der neuen Adresse stünden die Angaben des alten Datensatzes. Deshalb wird die Seite bei anderer
 * Nummer neu aufgebaut. Hilfethemen und Suchangaben in der Adresse sind davon nicht betroffen.
 */
@Injectable()
export class RecordReuseStrategy extends BaseRouteReuseStrategy {
  override shouldReuseRoute(future: ActivatedRouteSnapshot, current: ActivatedRouteSnapshot): boolean {
    return super.shouldReuseRoute(future, current)
      && ['id', 'section'].every((key) => future.params[key] === current.params[key]);
  }
}
