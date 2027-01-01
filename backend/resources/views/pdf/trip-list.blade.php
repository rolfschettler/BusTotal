{{-- Anlage „Fahrtenliste“ der Monatsrechnung. Wird im Beleg-PDF angehängt und als eigene Datei in die E-Rechnung eingebettet. --}}
<div style="margin-bottom: 3mm">
    <b style="font-size: 11pt">Anlage Fahrtenliste</b><br>
    zur Rechnung {{ $number ?: '(Entwurf)' }}@if ($period), Leistungszeitraum {{ $period }}@endif
</div>
<table style="width: 100%; border-collapse: collapse">
    <thead>
        <tr style="text-align: left; font-size: 7.5pt">
            <th style="border-bottom: 0.6pt solid #111; padding: 1.2mm 1.5mm; width: 8mm">Nr.</th>
            <th style="border-bottom: 0.6pt solid #111; padding: 1.2mm 1.5mm; width: 20mm">Datum</th>
            <th style="border-bottom: 0.6pt solid #111; padding: 1.2mm 1.5mm; width: 12mm">Abfahrt</th>
            <th style="border-bottom: 0.6pt solid #111; padding: 1.2mm 1.5mm">Fahrt</th>
            <th style="border-bottom: 0.6pt solid #111; padding: 1.2mm 1.5mm; width: 35mm">Fahrzeug</th>
            <th style="border-bottom: 0.6pt solid #111; padding: 1.2mm 1.5mm; width: 22mm; text-align: right">Netto</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($rows as $i => $row)
            <tr style="page-break-inside: avoid">
                <td style="border-bottom: 0.3pt solid #bbb; padding: 1mm 1.5mm">{{ $i + 1 }}</td>
                <td style="border-bottom: 0.3pt solid #bbb; padding: 1mm 1.5mm">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d.m.Y') }}</td>
                <td style="border-bottom: 0.3pt solid #bbb; padding: 1mm 1.5mm">{{ $row['time'] }}</td>
                <td style="border-bottom: 0.3pt solid #bbb; padding: 1mm 1.5mm">{{ $row['title'] }}@if ($row['number']) <span style="color: #555">({{ $row['number'] }})</span>@endif @if ($row['shift'] ?? null)<br><span style="color: #555">Schicht vom {{ \Illuminate\Support\Carbon::parse($row['shift'])->format('d.m.Y') }}</span>@endif</td>
                <td style="border-bottom: 0.3pt solid #bbb; padding: 1mm 1.5mm">{{ $row['vehicle'] ?? '–' }}</td>
                <td style="border-bottom: 0.3pt solid #bbb; padding: 1mm 1.5mm; text-align: right">{{ number_format((float) $row['net'], 2, ',', '.') }} €</td>
            </tr>
        @endforeach
    </tbody>
</table>
