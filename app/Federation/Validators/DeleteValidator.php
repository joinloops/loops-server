<?php

namespace App\Federation\Validators;

use App\Services\SanitizeService;

class DeleteValidator extends BaseValidator
{
    /**
     * Validates an incoming Delete activity.
     *
     * @throws \Exception if the activity is invalid.
     */
    public function validate(array $activity): void
    {
        if (! $this->hasRequiredFields($activity, ['type', 'actor', 'object'])) {
            throw new \Exception('Delete activity is missing required fields: type, actor, or object.');
        }

        if ($activity['type'] !== 'Delete') {
            throw new \Exception("Invalid activity type: expected 'Delete', got '{$activity['type']}'.");
        }

        if (! is_string($activity['actor'])) {
            throw new \Exception('Delete activity "actor" must be a string URI.');
        }

        if (is_array($activity['object']) && isset($activity['object']['type'])) {
            $allowedTypes = ['Person', 'Service', 'Tombstone', 'FeatureAuthorization', 'CoauthorAuthorization'];
            if (! in_array($activity['object']['type'], $allowedTypes)) {
                throw new \Exception("Delete activity 'object' has an invalid embedded type: '{$activity['object']['type']}'.");
            }

            if ($activity['object']['type'] === 'CoauthorAuthorization') {
                if (! isset($activity['object']['id']) || ! is_string($activity['object']['id'])) {
                    throw new \Exception('Delete CoauthorAuthorization is missing its id.');
                }

                $interactingObject = $activity['object']['interactingObject'] ?? null;
                if ($interactingObject !== null && (! is_string($interactingObject) || ! app(SanitizeService::class)->url($interactingObject, true))) {
                    throw new \Exception('Delete CoauthorAuthorization has an invalid interactingObject.');
                }
            }

            if ($activity['object']['type'] === 'FeatureAuthorization') {
                $required = ['id', 'interactingObject', 'interactionTarget'];
                foreach ($required as $field) {
                    if (! isset($activity['object'][$field]) || ! is_string($activity['object'][$field])) {
                        throw new \Exception("Delete FeatureAuthorization missing or invalid field: '{$field}'.");
                    }
                }

                $sanitize = app(SanitizeService::class);
                if (! $sanitize->url($activity['object']['interactingObject'], true)
                    || ! $sanitize->url($activity['object']['interactionTarget'], true)) {
                    throw new \Exception('Delete FeatureAuthorization has invalid URI references.');
                }
            }
        }

        $objectUrl = is_array($activity['object']) ? $activity['object']['id'] ?? null : $activity['object'];

        if (! $objectUrl || ! is_string($objectUrl)) {
            throw new \Exception('Delete activity "object" must be a string URI or an object with an "id" property.');
        }

        if (! app(SanitizeService::class)->url($activity['actor'], true)) {
            throw new \Exception('Delete activity "actor" URI is invalid.');
        }

        if (! app(SanitizeService::class)->url($objectUrl, true)) {
            throw new \Exception('Delete activity "object" URI is invalid.');
        }

        $actorHost = strtolower((string) parse_url($activity['actor'], PHP_URL_HOST));
        $objectHost = strtolower((string) parse_url($objectUrl, PHP_URL_HOST));

        if ($actorHost === '' || $actorHost !== $objectHost) {
            throw new \Exception("Delete activity actor '{$activity['actor']}' does not share an origin with the object '{$objectUrl}'.");
        }

        if ($this->isLocalObject($objectUrl)) {
            throw new \Exception("Delete activity rejected: a remote actor cannot delete a local object '{$objectUrl}'.");
        }
    }
}
