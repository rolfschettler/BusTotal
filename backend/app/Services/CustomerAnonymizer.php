<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;

/**
 * DSGVO Art. 17: personenbezogene Daten eines Kunden entfernen. Kunden- und Debitorennummer bleiben
 * erhalten, weil Rechnungen sie aufbewahren müssen (GoBD).
 */
class CustomerAnonymizer
{
    private const EVENT = 'anonymized';

    public function anonymize(Customer $customer): void
    {
        DB::transaction(function () use ($customer) {
            $this->erase($customer);
            AuditLog::record(self::EVENT, $customer);
        });
    }

    /**
     * Nach dem Zurückspielen einer Sicherung: Wer seitdem anonymisiert wurde, stünde sonst wieder mit allen Daten da.
     * Maßgeblich ist das Änderungsprotokoll, das eine Rücksicherung nicht zurücksetzt.
     *
     * @return int Anzahl erneut anonymisierter Kunden
     */
    public function reapply(): int
    {
        $ids = AuditLog::query()->where('event', self::EVENT)->where('auditable_type', (new Customer)->getMorphClass())
            ->distinct()->pluck('auditable_id');
        $count = 0;
        foreach ($ids->chunk(500) as $part) {
            foreach (Customer::withTrashed()->whereIn('id', $part)->get() as $customer) {
                if (! $this->isErased($customer)) {
                    DB::transaction(fn () => $this->erase($customer));
                    $count++;
                }
            }
        }

        return $count;
    }

    private function erase(Customer $customer): void
    {
        $customer->contacts()->delete();
        $customer->addresses()->delete();

        // saveQuietly: kein normaler Audit-Eintrag, sonst stünden die alten Daten im Protokoll.
        $customer->forceFill($this->erasedValues($customer))->saveQuietly();
        $customer->trashed() || $customer->delete();
    }

    private function erasedValues(Customer $customer): array
    {
        return [
            'company_name' => $customer->company_name ? 'Anonymisiert' : null,
            'salutation' => null,
            'first_name' => null,
            'last_name' => $customer->company_name ? null : 'Anonymisiert',
            'email' => null, 'invoice_email' => null, 'phone' => null, 'mobile' => null, 'website' => null, 'vat_id' => null,
            'street' => null, 'postal_code' => null, 'city' => null,
            'einvoice' => false, 'buyer_reference' => null,
            'notes' => null,
        ];
    }

    private function isErased(Customer $customer): bool
    {
        foreach ($this->erasedValues($customer) as $field => $value) {
            if ($customer->{$field} != $value) {
                return false;
            }
        }

        return $customer->trashed();
    }
}
