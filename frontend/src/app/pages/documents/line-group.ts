import { DocumentJourney } from '../../core/document.service';

/** Was eine Position ihrer Strecke zuordnet */
export interface GroupedLine {
  journey_section_id?: string | null;
  vehicle_type?: string | null;
}

/** Art und Bezeichnung einer Fahrt. Nennt die Bezeichnung die Art schon („Rückfahrt nach Ulm“), steht sie nicht doppelt da (wie JourneySection::heading). */
export function sectionHeading(s: { kind_label: string; title: string }): string {
  return /^(Rückfahrt|Ausflug) nach /.test(s.title) ? s.title : `${s.kind_label}: ${s.title}`;
}

/**
 * Überschrift über einer Gruppe von Positionen: Strecke und Fahrzeugbedarf. Nur an der ersten Position der Gruppe, sonst null.
 * Positionen ohne Strecke (von Hand angelegt) stehen unter „Weitere Positionen“, sobald der Beleg Strecken hat.
 */
export function lineGroupTitle(sections: DocumentJourney['sections'] | undefined, lines: GroupedLine[], i: number): string | null {
  if (!sections?.length) return null;
  const section = sections.find((s) => s.id === lines[i].journey_section_id);
  // Der Fahrzeugtyp trennt nur, wenn auf der Strecke verschiedene Fahrzeuge fahren
  const mixed = (section?.vehicles.length ?? 0) > 1;
  const key = (l: GroupedLine) => `${l.journey_section_id ?? ''}|${mixed ? (l.vehicle_type ?? '') : ''}`;
  if (i > 0 && key(lines[i]) === key(lines[i - 1])) return null;

  if (!section) return 'Weitere Positionen';

  const vehicle = section.vehicles.find((v) => v.type === lines[i].vehicle_type);
  const bus = vehicle?.label ? ` · ${vehicle.count > 1 ? vehicle.count + ' × ' : ''}${vehicle.label}` : '';
  // Einzelne Fahrt nach Strecke: Jeder Bus hat seine eigene Gruppe
  const no = section.bus_no && sections.length > 1 ? `Bus ${section.bus_no}, ` : '';
  return `${no}${sectionHeading(section)}${bus}`;
}
