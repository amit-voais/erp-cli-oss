<?php

namespace App\Cli\Writers;

use App\Contact;
use App\Utils\ContactUtil;

/**
 * Creates and updates contacts through the application's own path.
 *
 * Not a direct insert: ContactUtil assigns the reference number from the
 * business's own scheme and records the opening balance as a transaction. A
 * row put straight into the table would have neither, and would look correct
 * in the contacts list while being absent from the ledger.
 */
class ContactWriter
{
    public static function describe()
    {
        return [
            'create' => [
                'required' => ['type', 'name'],
                'optional' => ['supplier_business_name', 'mobile', 'email', 'contact_id',
                    'tax_number', 'address_line_1', 'address_line_2', 'city', 'state', 'country',
                    'zip_code', 'credit_limit', 'pay_term_number', 'pay_term_type', 'opening_balance'],
                'notes' => 'type is one of customer, supplier, both. mobile is required for customers by the app itself.',
            ],
            'update' => [
                'required' => ['id'],
                'optional' => ['name', 'supplier_business_name', 'mobile', 'email', 'tax_number',
                    'address_line_1', 'city', 'state', 'country', 'zip_code', 'credit_limit'],
            ],
        ];
    }

    public static function create(array $input, $business_id, $user_id)
    {
        $allowed = array_merge(
            self::describe()['create']['required'],
            self::describe()['create']['optional']
        );

        $data = array_intersect_key($input, array_flip($allowed));

        if (empty($data['type']) || ! in_array($data['type'], ['customer', 'supplier', 'both'])) {
            throw new \InvalidArgumentException('type must be customer, supplier or both');
        }

        if (empty($data['name'])) {
            throw new \InvalidArgumentException('name is required');
        }

        $data['business_id'] = $business_id;
        $data['created_by'] = $user_id;

        /* A dry run describes the contact and stops. This check has to sit
           here, before ContactUtil is reached, because createNewContact
           writes the row, the reference number and the opening balance
           transaction the moment it is called. */
        if (empty($input['commit'])) {
            return array_merge(
                array_intersect_key($data, array_flip(['type', 'name', 'mobile', 'email',
                    'tax_number', 'city', 'state', 'opening_balance'])),
                ['committed' => false, 'contact_id' => $data['contact_id'] ?? '(generated)']
            );
        }

        /* createNewContact answers with ['success' => …, 'data' => $contact,
           'msg' => …] rather than the model, so reading ->id off the return
           value silently gave null and the caller got a contact it could not
           refer to. */
        $created = app(ContactUtil::class)->createNewContact($data);
        $contact = $created['data'] ?? null;

        if (! $contact) {
            throw new \RuntimeException($created['msg'] ?? 'The contact could not be created');
        }

        /* The id and the generated reference come back, because a caller that
           has just created a contact almost always wants to invoice it next
           and otherwise has no way to find out what it was called. */
        return [
            'committed' => true,
            'id' => $contact->id,
            'contact_id' => $contact->contact_id,
            'name' => $contact->name,
            'type' => $contact->type,
        ];
    }

    public static function update(array $input, $business_id, $user_id)
    {
        $contact = Contact::where('business_id', $business_id)->find($input['id'] ?? null);

        if (! $contact) {
            throw new \InvalidArgumentException('No such contact in this business');
        }

        $allowed = self::describe()['update']['optional'];
        $fields = array_intersect_key($input, array_flip($allowed));

        if (empty($input['commit'])) {
            return ['committed' => false, 'contact_id' => $contact->id,
                'would_change' => $fields];
        }

        $contact->fill($fields);
        $contact->save();

        return $contact;
    }
}
