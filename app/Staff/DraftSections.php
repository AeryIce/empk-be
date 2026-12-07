<?php

namespace App\Staff;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class DraftSections
{
    public function validate(array $payload): array
    {
        $plain = static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && strip_tags($value) !== $value) {
                $fail('Use plain text.');
            }
        };
        $result = Validator::make(['sections' => $payload], [
            'sections' => 'required|array:contact,about,facilities',
            'sections.contact' => 'sometimes|array:address,city,province,postal_code,latitude,longitude,phone,email,website',
            'sections.contact.address' => ['nullable', 'string', 'max:255', $plain],
            'sections.contact.city' => ['nullable', 'string', 'max:100', $plain],
            'sections.contact.province' => ['nullable', 'string', 'max:100', $plain],
            'sections.contact.postal_code' => 'nullable|string|max:10|regex:/\A[0-9 -]+\z/',
            'sections.contact.latitude' => 'nullable|numeric|between:-90,90',
            'sections.contact.longitude' => 'nullable|numeric|between:-180,180',
            'sections.contact.phone' => 'nullable|string|max:35|regex:/\A[+0-9 ()-]+\z/',
            'sections.contact.email' => 'nullable|email:rfc|max:150',
            'sections.contact.website' => 'nullable|url:https|max:255',
            'sections.about' => 'sometimes|array:description,programs',
            'sections.about.description' => ['nullable', 'string', 'max:2500', $plain],
            'sections.about.programs' => 'sometimes|array|list|max:12',
            'sections.about.programs.*' => ['required', 'string', 'max:160', $plain],
            'sections.facilities' => 'sometimes|array:items',
            'sections.facilities.items' => 'sometimes|array|list|max:20',
            'sections.facilities.items.*' => ['required', 'string', 'max:160', $plain],
        ])->validate()['sections'];
        foreach (['latitude', 'longitude'] as $coordinate) {
            if (isset($result['contact'][$coordinate])) {
                $result['contact'][$coordinate] = (float) $result['contact'][$coordinate];
            }
        }

        return $result;
    }

    public function missing(array $draft): array
    {
        return array_values(array_filter([
            empty($draft['contact']['address']) ? 'contact.address' : null,
            empty($draft['contact']['phone']) && empty($draft['contact']['email']) ? 'contact.phone_or_email' : null,
            empty($draft['about']['description']) ? 'about.description' : null,
        ]));
    }

    public function requireComplete(array $draft): void
    {
        $errors = [];
        foreach ($this->missing($draft) as $field) {
            $errors[$field] = ['Required to submit for review.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
