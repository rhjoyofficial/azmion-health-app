<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Export;

/**
 * The check an export's data.json passes before it is stored (plan-WP-08 decision 30): the Bundle and each resource
 * have the fields FHIR R4 requires of their type, the coded values are from the R4 value sets, and every resource
 * points at the one Patient of the file. It is a shape check of what this app writes, not a full FHIR validator; the
 * result is kept on the export job (`fhir_validation`). An error names the resource and the field, never a value.
 */
final class FhirShape
{
    private const array GENDERS = ['male', 'female', 'other', 'unknown'];

    private const array CONSENT_STATUSES = ['draft', 'proposed', 'active', 'rejected', 'inactive', 'entered-in-error'];

    private const array SEVERITIES = ['mild', 'moderate', 'severe'];

    private const array DOCUMENT_STATUSES = ['current', 'superseded', 'entered-in-error'];

    private const array OBSERVATION_STATUSES = ['registered', 'preliminary', 'final', 'amended', 'corrected', 'cancelled', 'entered-in-error', 'unknown'];

    private const array APPOINTMENT_STATUSES = ['proposed', 'pending', 'booked', 'arrived', 'fulfilled', 'cancelled', 'noshow', 'entered-in-error', 'checked-in', 'waitlist'];

    private const array ANSWER_STATUSES = ['in-progress', 'completed', 'amended', 'entered-in-error', 'stopped'];

    private const array ORDER_STATUSES = ['active', 'on-hold', 'cancelled', 'completed', 'entered-in-error', 'stopped', 'draft', 'unknown'];

    private const array CONSULT_STATUSES = ['planned', 'arrived', 'triaged', 'in-progress', 'onleave', 'finished', 'cancelled', 'entered-in-error', 'unknown'];

    private const array MESSAGE_STATUSES = ['preparation', 'in-progress', 'not-done', 'on-hold', 'stopped', 'completed', 'entered-in-error', 'unknown'];

    private const array REQUEST_STATUSES = ['draft', 'active', 'on-hold', 'revoked', 'completed', 'entered-in-error', 'unknown'];

    private const array REQUEST_INTENTS = ['proposal', 'plan', 'directive', 'order', 'original-order', 'reflex-order', 'filler-order', 'instance-order', 'option'];

    /** The field of each type that must point at the Patient of the file. */
    private const array SUBJECT = ['RelatedPerson' => 'patient', 'AllergyIntolerance' => 'patient', 'Condition' => 'subject', 'Consent' => 'patient',
        'DocumentReference' => 'subject', 'Observation' => 'subject', 'MedicationRequest' => 'subject',
        'Encounter' => 'subject', 'Communication' => 'subject', 'ServiceRequest' => 'subject'];

    /**
     * @param  array<array-key, mixed>  $bundle
     * @return array{valid: bool, checked: int, errors: list<string>}
     */
    public static function check(array $bundle): array
    {
        $errors = [];
        if (($bundle['resourceType'] ?? null) !== 'Bundle') {
            $errors[] = 'Bundle: resourceType';
        }
        if (($bundle['type'] ?? null) !== 'collection') {
            $errors[] = 'Bundle: type';
        }
        $entries = is_array($bundle['entry'] ?? null) ? array_values($bundle['entry']) : [];
        $resources = [];
        foreach ($entries as $entry) {
            $resources[] = is_array($entry) && is_array($entry['resource'] ?? null) ? $entry['resource'] : [];
        }
        $patients = array_values(array_filter($resources, fn (array $resource): bool => ($resource['resourceType'] ?? null) === 'Patient'));
        if (count($patients) !== 1) {
            $errors[] = $patients === [] ? 'Bundle: no Patient' : 'Bundle: more than one Patient';
        }
        $patient = is_string($patients[0]['id'] ?? null) ? 'Patient/'.$patients[0]['id'] : null;

        foreach ($resources as $resource) {
            $type = is_string($resource['resourceType'] ?? null) ? $resource['resourceType'] : '?';
            $id = is_string($resource['id'] ?? null) && $resource['id'] !== '' ? $resource['id'] : null;
            foreach (self::wrong($type, $resource, $patient) as $field) {
                $errors[] = $type.'/'.($id ?? '?').': '.$field;
            }
            if ($id === null) {
                $errors[] = "{$type}/?: id";
            }
        }

        return ['valid' => $errors === [], 'checked' => count($resources), 'errors' => $errors];
    }

    /**
     * @param  array<array-key, mixed>  $resource
     * @return list<string> the fields of the resource that are missing or wrong
     */
    private static function wrong(string $type, array $resource, ?string $patient): array
    {
        $wrong = [];
        $subject = self::SUBJECT[$type] ?? null;
        if ($subject !== null && ($patient === null || ($resource[$subject]['reference'] ?? null) !== $patient)) {
            $wrong[] = "{$subject}.reference";
        }

        switch ($type) {
            case 'Patient':
                if (! self::texts($resource['name'] ?? null)) {
                    $wrong[] = 'name';
                }
                if (array_key_exists('gender', $resource) && ! in_array($resource['gender'], self::GENDERS, true)) {
                    $wrong[] = 'gender';
                }
                if (array_key_exists('birthDate', $resource) && ! self::isDay($resource['birthDate'])) {
                    $wrong[] = 'birthDate';
                }
                break;
            case 'RelatedPerson':
                // Somebody who no longer cares for the person is given without a name: then the relationship says who it was.
                if (! self::texts($resource[array_key_exists('name', $resource) ? 'name' : 'relationship'] ?? null)) {
                    $wrong[] = 'name';
                }
                break;
            case 'AllergyIntolerance':
                if (! self::concept($resource['code'] ?? null)) {
                    $wrong[] = 'code';
                }
                foreach (is_array($resource['reaction'] ?? null) ? $resource['reaction'] : [] as $reaction) {
                    if (is_array($reaction) && array_key_exists('severity', $reaction) && ! in_array($reaction['severity'], self::SEVERITIES, true)) {
                        $wrong[] = 'reaction.severity';
                    }
                }
                break;
            case 'Condition':
                if (! self::concept($resource['code'] ?? null)) {
                    $wrong[] = 'code';
                }
                break;
            case 'Consent':
                if (! in_array($resource['status'] ?? null, self::CONSENT_STATUSES, true)) {
                    $wrong[] = 'status';
                }
                if (! self::concept($resource['scope'] ?? null)) {
                    $wrong[] = 'scope';
                }
                $category = $resource['category'] ?? null;
                if (! is_array($category) || $category === [] || array_filter($category, fn (mixed $one): bool => ! self::concept($one)) !== []) {
                    $wrong[] = 'category';
                }
                if (! self::isMoment($resource['dateTime'] ?? null)) {
                    $wrong[] = 'dateTime';
                }
                break;
            case 'DocumentReference':
                if (! in_array($resource['status'] ?? null, self::DOCUMENT_STATUSES, true)) {
                    $wrong[] = 'status';
                }
                if (array_key_exists('type', $resource) && ! self::concept($resource['type'])) {
                    $wrong[] = 'type';
                }
                if (array_key_exists('date', $resource) && ! self::isMoment($resource['date'])) {
                    $wrong[] = 'date';
                }
                $content = $resource['content'] ?? null;
                if (! is_array($content) || $content === [] || array_filter($content, fn (mixed $one): bool => ! is_array($one) || ! is_array($one['attachment'] ?? null) || $one['attachment'] === []) !== []) {
                    $wrong[] = 'content';
                }
                break;
            case 'Observation':
                if (! in_array($resource['status'] ?? null, self::OBSERVATION_STATUSES, true)) {
                    $wrong[] = 'status';
                }
                if (! self::concept($resource['code'] ?? null)) {
                    $wrong[] = 'code';
                }
                $at = $resource['effectiveDateTime'] ?? null;
                if (array_key_exists('effectiveDateTime', $resource) && ! self::isDay($at) && ! self::isMoment($at)) {
                    $wrong[] = 'effectiveDateTime';
                }
                if (array_key_exists('valueQuantity', $resource) && ! self::isQuantity($resource['valueQuantity'])) {
                    $wrong[] = 'valueQuantity';
                }
                break;
            case 'Appointment':
                if (! in_array($resource['status'] ?? null, self::APPOINTMENT_STATUSES, true)) {
                    $wrong[] = 'status';
                }
                // The one who is seen stands first; a doctor whose name is gone is left out.
                if ($patient === null || data_get($resource, 'participant.0.actor.reference') !== $patient) {
                    $wrong[] = 'participant';
                }
                break;
            case 'MedicationRequest':
                if (! in_array($resource['status'] ?? null, self::ORDER_STATUSES, true)) {
                    $wrong[] = 'status';
                }
                if (($resource['intent'] ?? null) !== 'order') {
                    $wrong[] = 'intent';
                }
                if (! self::concept($resource['medicationCodeableConcept'] ?? null)) {
                    $wrong[] = 'medicationCodeableConcept';
                }
                break;
            case 'QuestionnaireResponse':
                if (! in_array($resource['status'] ?? null, self::ANSWER_STATUSES, true)) {
                    $wrong[] = 'status';
                }
                if ($patient === null || data_get($resource, 'subject.reference') !== $patient) {
                    $wrong[] = 'subject.reference';
                }
                foreach (is_array($resource['item'] ?? null) ? $resource['item'] : [] as $item) {
                    if (! is_array($item) || ! is_string($item['linkId'] ?? null) || $item['linkId'] === '') {
                        $wrong[] = 'item.linkId';
                    }
                }
                break;
            case 'Encounter':
                if (! in_array($resource['status'] ?? null, self::CONSULT_STATUSES, true)) {
                    $wrong[] = 'status';
                }
                // R4: how it was held, one coding and not a concept.
                if (! is_string(data_get($resource, 'class.code')) || data_get($resource, 'class.code') === '') {
                    $wrong[] = 'class';
                }
                $period = $resource['period'] ?? [];
                if (! is_array($period) || array_filter($period, fn (mixed $at): bool => ! self::isMoment($at)) !== []) {
                    $wrong[] = 'period';
                }
                break;
            case 'Communication':
                if (! in_array($resource['status'] ?? null, self::MESSAGE_STATUSES, true)) {
                    $wrong[] = 'status';
                }
                if (! self::isMoment($resource['sent'] ?? null)) {
                    $wrong[] = 'sent';
                }
                // A paper has no words here: it stands in the part of the health record.
                if (array_key_exists('payload', $resource) && ! is_string(data_get($resource, 'payload.0.contentString'))) {
                    $wrong[] = 'payload';
                }
                break;
            case 'ServiceRequest':
                if (! in_array($resource['status'] ?? null, self::REQUEST_STATUSES, true)) {
                    $wrong[] = 'status';
                }
                if (! in_array($resource['intent'] ?? null, self::REQUEST_INTENTS, true)) {
                    $wrong[] = 'intent';
                }
                break;
            default:
                $wrong[] = 'resourceType';
        }

        return $wrong;
    }

    /** A non-empty list of names, each with a text. */
    private static function texts(mixed $names): bool
    {
        if (! is_array($names) || $names === []) {
            return false;
        }
        foreach ($names as $name) {
            if (! is_array($name) || ! is_string($name['text'] ?? null) || $name['text'] === '') {
                return false;
            }
        }

        return true;
    }

    /** A CodeableConcept that says something: a text or at least one coding with a code. */
    private static function concept(mixed $concept): bool
    {
        if (! is_array($concept)) {
            return false;
        }
        if (is_string($concept['text'] ?? null) && $concept['text'] !== '') {
            return true;
        }
        foreach (is_array($concept['coding'] ?? null) ? $concept['coding'] : [] as $coding) {
            if (is_array($coding) && is_string($coding['code'] ?? null) && $coding['code'] !== '') {
                return true;
            }
        }

        return false;
    }

    /** A number with the unit it is in: without the unit a value of a test says nothing. */
    private static function isQuantity(mixed $value): bool
    {
        return is_array($value) && (is_int($value['value'] ?? null) || is_float($value['value'] ?? null)) && is_string($value['unit'] ?? null) && $value['unit'] !== '';
    }

    private static function isMoment(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})\z/', $value) === 1;
    }

    private static function isDay(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A\d{4}(-\d{2}(-\d{2})?)?\z/', $value) === 1;
    }
}
