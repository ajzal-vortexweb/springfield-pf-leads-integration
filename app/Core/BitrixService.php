<?php

namespace App\Core;

use App\Core\PFService;
use App\Core\Logger;
use CRest;

require __DIR__ . '/../../crest/crest.php';

class BitrixService
{
    public function createContact(array $data): int
    {
        try {
            $contacts = $this->parseContacts($data['contacts'] ?? []);
            $existingContactId = $this->findExistingContact($contacts);

            if ($existingContactId) {
                Logger::log(['event' => 'bitrix.contact.exists', 'contact_id' => $existingContactId]);

                return $existingContactId;
            }

            $fields = ['NAME' => $data['name'] ?? ''];

            if (!empty($contacts['PHONE'])) {
                $fields['PHONE'] = $contacts['PHONE'];
            }
            if (!empty($contacts['EMAIL'])) {
                $fields['EMAIL'] = $contacts['EMAIL'];
            }

            $response = CRest::call('crm.contact.add', ['fields' => $fields]);

            return (int)($response['result'] ?? 0);
        } catch (\Exception $e) {
            Logger::log(['event' => 'bitrix.create.contact.error', 'error' => $e->getMessage()]);
            throw new \Exception('Error creating Bitrix contact: ' . $e->getMessage());
        }
    }

    private function findExistingContact(array $contacts): ?int
    {
        try {
            foreach (['PHONE', 'EMAIL'] as $type) {
                foreach ($contacts[$type] ?? [] as $item) {
                    $response = CRest::call('crm.contact.list', [
                        'filter' => [$type => $item['VALUE']],
                        'select' => ['ID']
                    ]);
                    if (!empty($response['result'][0]['ID'])) {
                        return (int)$response['result'][0]['ID'];
                    }
                }
            }
        } catch (\Exception $e) {
            Logger::log(['event' => 'bitrix.find.contact.error', 'error' => $e->getMessage()]);
        }

        return null;
    }

    public function createLead(array $data, int $contactId): int
    {
        try {
            $payload = $data['payload'] ?? [];
            $sender = $payload['sender'] ?? [];
            $listingId = $payload['listing']['id'] ?? null;
            $channel = $payload['channel'] ?? 'unknown';

            $listing = $this->fetchListingDetails($listingId);
            $spaListing = $this->fetchListingFromSpa($listingId);
            $title = $this->composeLeadTitle($channel, $listing);

            $isSpa = LEAD_DESTINATION !== 'LEAD' && LEAD_DESTINATION !== 'DEAL';
            $assignedById = (int) ($this->getResponsiblePersonId($listing['reference'], $listingId) ?? DEFAULT_RESPONSIBLE_PERSON_ID);

            // Build comment parts (shared across all types)
            $commentParts = $this->buildCommentParts($payload, $sender, $listing, $spaListing);
            $commentString = implode("\n", $commentParts);

            if ($isSpa) {
                $fields = [
                    'title' => $title,
                    'stageId' => 'NEW',
                    'contactId' => $contactId,
                    'sourceId' => PF_LEAD_SOURCE_ID,
                    'assignedById' => $assignedById,
                    LEAD_COMMENT_FIELD => $commentString,
                    LEAD_REFERENCE_FIELD_ID => $listing['reference'] ?? '',
                    LEAD_PROPERTY_LINK_FIELD_ID => "https://propertyfinder.ae/go/{$listing['id']}",
                    LEAD_TRACKING_LINK_FIELD_ID => $payload['responseLink'] ?? '',
                    LEAD_SUB_SOURCE_FIELD_ID => $this->getSubSourceId($channel) ?: null,
                    LEAD_AGENT_NAME_FIELD_ID => $spaListing[AGENT_NAME_FIELD_ID] ?? null,
                    LEAD_LOCATION_FIELD_ID => $spaListing[LOCATION_FIELD_ID] ?? null,
                    LEAD_SUB_LOCATION_FIELD_ID => $spaListing[SUB_LOCATION_FIELD_ID] ?? null,
                    LEAD_BEDROOMS_FIELD_ID => $listing['bedrooms'] ?? null,
                    LEAD_BEDROOMS_FIELD_ID_ALT => $this->getBedroomId($listing['bedrooms'] ?? null),
                    LEAD_CATEGORY_FIELD_ID => $listing['category'] ?? null,
                    LEAD_TYPE_FIELD_ID => $listing['type'] ?? null,
                    LEAD_ENQUIRY_DATE_FIELD_ID => $payload['timestamp'] ?? null,
                    LEAD_CREATED_DATE_FIELD_ID => (new \DateTime())->format('Y-m-d H:i:s')
                ];

                if (!empty(CATEGORY_ID)) {
                    $fields['categoryId'] = CATEGORY_ID;
                }
            } elseif (LEAD_DESTINATION === 'LEAD') {
                $fields = [
                    'TITLE'          => $title,
                    'STATUS_ID'      => 'NEW',
                    'CONTACT_ID'     => $contactId,
                    'SOURCE_ID'      => PF_LEAD_SOURCE_ID,
                    'ASSIGNED_BY_ID' => $assignedById,
                    'COMMENTS'       => $commentString,
                    'NAME'           => $sender['name'] ?? '',
                    LEAD_REFERENCE_FIELD_ID => $listing['reference'] ?? '',
                    LEAD_PROPERTY_LINK_FIELD_ID => "https://propertyfinder.ae/go/{$listing['id']}",
                    LEAD_TRACKING_LINK_FIELD_ID => $payload['responseLink'] ?? '',
                    LEAD_SUB_SOURCE_FIELD_ID => $this->getSubSourceId($channel) ?: null,
                    LEAD_AGENT_NAME_FIELD_ID => $spaListing[AGENT_NAME_FIELD_ID] ?? null,
                    LEAD_LOCATION_FIELD_ID => $spaListing[LOCATION_FIELD_ID] ?? null,
                    LEAD_SUB_LOCATION_FIELD_ID => $spaListing[SUB_LOCATION_FIELD_ID] ?? null,
                    LEAD_BEDROOMS_FIELD_ID => $listing['bedrooms'] ?? null,
                    LEAD_BEDROOMS_FIELD_ID_ALT => $this->getBedroomId($listing['bedrooms'] ?? null),
                    LEAD_CATEGORY_FIELD_ID => $listing['category'] ?? null,
                    LEAD_TYPE_FIELD_ID => $listing['type'] ?? null,
                    LEAD_ENQUIRY_DATE_FIELD_ID => $payload['timestamp'] ?? null,
                    LEAD_CREATED_DATE_FIELD_ID => (new \DateTime())->format('Y-m-d H:i:s')
                ];

                if (!empty(CATEGORY_ID)) {
                    $fields['CATEGORY_ID'] = CATEGORY_ID;
                }

                $contacts = $this->parseContacts($sender['contacts'] ?? []);
                if (!empty($contacts['PHONE'])) {
                    $fields['PHONE'] = $contacts['PHONE'];
                }
                if (!empty($contacts['EMAIL'])) {
                    $fields['EMAIL'] = $contacts['EMAIL'];
                }
            } else { // DEAL
                $fields = [
                    'TITLE'          => $title,
                    'STATUS_ID'      => 'NEW',
                    'CONTACT_ID'     => $contactId,
                    'SOURCE_ID'      => PF_LEAD_SOURCE_ID,
                    'ASSIGNED_BY_ID' => $assignedById,
                    'COMMENTS'       => $commentString,
                    LEAD_REFERENCE_FIELD_ID => $listing['reference'] ?? '',
                    LEAD_PROPERTY_LINK_FIELD_ID => "https://propertyfinder.ae/go/{$listing['id']}",
                    LEAD_TRACKING_LINK_FIELD_ID => $payload['responseLink'] ?? '',
                    LEAD_SUB_SOURCE_FIELD_ID => $this->getSubSourceId($channel) ?: null,
                    LEAD_AGENT_NAME_FIELD_ID => $spaListing[AGENT_NAME_FIELD_ID] ?? null,
                    LEAD_LOCATION_FIELD_ID => $spaListing[LOCATION_FIELD_ID] ?? null,
                    LEAD_SUB_LOCATION_FIELD_ID => $spaListing[SUB_LOCATION_FIELD_ID] ?? null,
                    LEAD_BEDROOMS_FIELD_ID => $listing['bedrooms'] ?? null,
                    LEAD_BEDROOMS_FIELD_ID_ALT => $this->getBedroomId($listing['bedrooms'] ?? null),
                    LEAD_CATEGORY_FIELD_ID => $listing['category'] ?? null,
                    LEAD_TYPE_FIELD_ID => $listing['type'] ?? null,
                    LEAD_ENQUIRY_DATE_FIELD_ID => $payload['timestamp'] ?? null,
                    LEAD_CREATED_DATE_FIELD_ID => (new \DateTime())->format('Y-m-d H:i:s')
                ];

                if (!empty(CATEGORY_ID)) {
                    $fields['CATEGORY_ID'] = CATEGORY_ID;
                }
            }

            // Determine Bitrix method
            if (LEAD_DESTINATION === 'LEAD') {
                $method = 'crm.lead.add';
            } elseif (LEAD_DESTINATION === 'DEAL') {
                $method = 'crm.deal.add';
            } else {
                $method = 'crm.item.add';
                $entityTypeId = SPA_ENTITY_TYPE_ID;
                if (!$entityTypeId) {
                    throw new \Exception('Entity type ID not found');
                }
            }

            $params = ['fields' => $fields];
            if ($isSpa) {
                $params['entityTypeId'] = $entityTypeId;
            }

            Logger::log(['event' => 'bitrix.create.lead', 'method' => $method, 'params' => $params]);

            $response = CRest::call($method, $params);
            Logger::log(['event' => 'bitrix.create.lead.response', 'method' => $method, 'response' => $response]);

            if (isset($response['error'])) {
                Logger::log([
                    'event' => 'bitrix.create.lead.error',
                    'error' => $response['error_description'] ?? 'No error description provided'
                ]);
                throw new \Exception('Error creating Bitrix lead (Bitrix): ' . ($response['error_description'] ?? 'Unknown error'));
            }

            return (int)(
                LEAD_DESTINATION === 'LEAD' || LEAD_DESTINATION === 'DEAL'
                ? ($response['result'] ?? 0)
                : ($response['result']['item']['id'] ?? 0)
            );
        } catch (\Exception $e) {
            Logger::log(['event' => 'bitrix.create.lead.error', 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            throw new \Exception('Error creating Bitrix lead: ' . $e->getMessage());
        }
    }

    private function buildCommentParts(array $payload, array $sender, array $listing, ?array $spaListing): array
    {
        $commentParts = [];

        // PF Property Link
        if (!empty($listing['id'])) {
            $commentParts[] = "PF Property Link: https://propertyfinder.ae/go/{$listing['id']}";
        }

        // PF Response Link
        if (!empty($payload['responseLink'])) {
            $commentParts[] = "PF Response Link: {$payload['responseLink']}";
        }

        // Sender Info
        if (!empty($sender['name'])) {
            $commentParts[] = "Sender Name: {$sender['name']}";
        }

        // Property Info
        if (!empty($listing['bedrooms'])) {
            $commentParts[] = "Bedrooms: {$listing['bedrooms']}";
        }
        if (!empty($listing['bathrooms'])) {
            $commentParts[] = "Bathrooms: {$listing['bathrooms']}";
        }
        if (!empty($listing['furnishingType'])) {
            $commentParts[] = "Furnishing Type: {$listing['furnishingType']}";
        }
        if (!empty($listing['size'])) {
            $commentParts[] = "Size: {$listing['size']} sqft";
        }

        // Price Info
        if (!empty($listing['price']['amounts']) && is_array($listing['price']['amounts'])) {
            foreach ($listing['price']['amounts'] as $key => $value) {
                if (!empty($value)) {
                    $type = ucfirst($key);
                    $formattedPrice = number_format($value);
                    $commentParts[] = "Price: {$formattedPrice} ({$type})";
                    break;
                }
            }
        }

        if (!empty($listing['projectStatus'])) {
            $commentParts[] = "Project Status: {$listing['projectStatus']}";
        }
        if (!empty($listing['type'])) {
            $commentParts[] = "Property Type: {$listing['type']}";
        }
        if (!empty($listing['uaeEmirate'])) {
            $emirate = ucfirst($listing['uaeEmirate']);
            $commentParts[] = "UAE Emirate: {$emirate}";
        }
        if (!empty($spaListing[LOCATION_FIELD_ID])) {
            $location = ucfirst($spaListing[LOCATION_FIELD_ID]);
            $commentParts[] = "Location: {$location}";
        }

        // Contact Info
        $contacts = $this->parseContacts($sender['contacts'] ?? []);
        if (!empty($contacts['PHONE'])) {
            $phones = array_column($contacts['PHONE'], 'VALUE');
            $commentParts[] = "Phone(s): " . implode(', ', $phones);
        }
        if (!empty($contacts['EMAIL'])) {
            $emails = array_column($contacts['EMAIL'], 'VALUE');
            $commentParts[] = "Email(s): " . implode(', ', $emails);
        }

        return $commentParts;
    }

    private function parseContacts(array $contacts): array
    {
        $result = ['PHONE' => [], 'EMAIL' => []];

        foreach ($contacts as $contact) {
            $type = strtolower($contact['type'] ?? '');
            $value = trim($contact['value'] ?? '');

            if (!$value) continue;

            if ($type === 'phone') {
                $result['PHONE'][] = ['VALUE' => $value, 'VALUE_TYPE' => 'WORK'];
            } elseif ($type === 'email') {
                $result['EMAIL'][] = ['VALUE' => $value, 'VALUE_TYPE' => 'WORK'];
            }
        }

        return $result;
    }

    private function fetchListingDetails(?string $listingId): ?array
    {
        if (!$listingId) return null;

        try {
            $pfService = new PFService();
            $results = $pfService->fetchListings(['filter' => ['ids' => $listingId]])['results'] ?? [];

            return $results[0] ?? null;
        } catch (\Exception $e) {
            Logger::log(['event' => 'bitrix.fetch.listing.error', 'error' => $e->getMessage()]);
            return null;
        }
    }

    private function fetchListingFromSpa(?string $listingId): ?array
    {
        if (!$listingId) return null;

        try {
            $params = [
                'entityTypeId' => (int) LISTINGS_ENTITY_TYPE_ID,
                'filter' => [PF_ID_FIELD_ID => $listingId],
                'select' => [LOCATION_FIELD_ID, AGENT_NAME_FIELD_ID]
            ];

            $response = CRest::call("crm.item.list", $params);

            Logger::log([
                'event' => 'bitrix.fetch.listing.location',
                'listing_id' => $listingId,
                'params' => $params,
                'response_raw' => $response
            ]);

            if (!$response || empty($response['result'])) {
                Logger::log([
                    'event' => 'bitrix.fetch.listing.location.error',
                    'listing_id' => $listingId,
                    'http_code' => null,
                    'error' => $response['error'] ?? 'No response',
                    'response_raw' => $response
                ]);
                return null;
            }

            return $response['result']['items'][0] ?? null;
        } catch (\Exception $e) {
            Logger::log(['event' => 'bitrix.fetch.listing.location.error', 'error' => $e->getMessage()]);
            return null;
        }
    }

    private function composeLeadTitle(string $channel, ?array $listing): string
    {
        $title = 'Property Finder - ' . ucfirst($channel);
        if (!empty($listing['reference'])) {
            $title .= ' - ' . $listing['reference'];
        }
        return $title;
    }

    private function getUserId(array $filter): ?int
    {
        try {
            $response = CRest::call('user.get', ['FILTER' => [...$filter, 'ACTIVE' => 'Y']]);
            if (!empty($response['result'][0]['ID'])) {
                return (int)$response['result'][0]['ID'];
            }
        } catch (\Exception $e) {
            Logger::log(['event' => 'bitrix.get.user.error', 'error' => $e->getMessage()]);
        }
        return null;
    }

    private function getSubSourceId(string $channel): ?int
    {
        $mapping = [
            'whatsapp' => 115,
            'email' => 117,
            'call' => 116,
        ];

        return $mapping[$channel] ?? null;
    }

    private function getBedroomId(?string $bedrooms): ?int
    {
        if ($bedrooms === null) {
            return null;
        }

        $mapping = [
            '0' => 303,
            '1' => 304,
            '2' => 305,
            '3' => 306,
            '4' => 307,
            '5' => 308,
            '6' => 309,
        ];

        // Handle 7 and above
        if ((int)$bedrooms >= 7) {
            return 310;
        }

        return $mapping[$bedrooms] ?? null;
    }

    public function getResponsiblePersonId(?string $propertyReference, ?string $listingId): ?int
    {
        try {
            if (!$propertyReference && !$listingId) return null;

            // Try lookup by propertyReference first
            $filtersToTry = [];
            if ($propertyReference) {
                $filtersToTry[] = [REFERENCE_FIELD_ID => $propertyReference];
            }
            if ($listingId) {
                $filtersToTry[] = [PF_ID_FIELD_ID => $listingId];
            }

            foreach ($filtersToTry as $filter) {
                $params = [
                    'entityTypeId' => (int) LISTINGS_ENTITY_TYPE_ID,
                    'filter' => $filter,
                    'select' => [OWNER_ID_FIELD_ID, OWNER_NAME_FIELD_ID, OWNER_NAME_FIELD_ID_ALT, AGENT_EMAIL_FIELD_ID]
                ];

                $response = CRest::call("crm.item.list", $params);

                Logger::log([
                    'event' => 'external.contact.api.response',
                    'filter' => $filter,
                    'params' => $params,
                    'response_raw' => $response
                ]);

                if (!$response || empty($response['result']['items'])) {
                    Logger::log([
                        'event' => 'external.contact.api.error',
                        'filter' => $filter,
                        'http_code' => null,
                        'error' => $response['error'] ?? 'No response',
                        'response_raw' => $response
                    ]);
                    continue; // try next filter (listingId if propertyReference failed)
                }

                $contactData = $response['result']['items'][0] ?? [];

                if (!empty($contactData[OWNER_ID_FIELD_ID])) {
                    return (int)$contactData[OWNER_ID_FIELD_ID];
                }

                $ownerName = $contactData[OWNER_NAME_FIELD_ID] ?? $contactData[OWNER_NAME_FIELD_ID_ALT] ?? null;
                $agentEmail = $contactData[AGENT_EMAIL_FIELD_ID] ?? null;

                if (!$ownerName && !$agentEmail) {
                    Logger::log([
                        'event' => 'contact.emails.missing',
                        'filter' => $filter,
                        'response' => $contactData
                    ]);
                    continue;
                }

                // First try ownerName
                if ($ownerName) {
                    $nameParts = preg_split('/\s+/', trim($ownerName));

                    if (count($nameParts) >= 2) {
                        for ($i = 1; $i < count($nameParts); $i++) {
                            $firstName = implode(' ', array_slice($nameParts, 0, $i));
                            $lastName = implode(' ', array_slice($nameParts, $i));

                            $userId = $this->getUserId([
                                '%NAME' => $firstName,
                                '%LAST_NAME' => $lastName,
                                '!ID' => IDS_TO_IGNORE
                            ]);

                            if ($userId) {
                                return $userId;
                            }
                        }
                    } else {
                        $userId = $this->getUserId([
                            '%NAME' => $ownerName,
                        ]);

                        if ($userId) {
                            return $userId;
                        }
                    }
                }

                // Fallback to agent_email
                if ($agentEmail) {
                    $userId = $this->getUserId([
                        '%EMAIL' => $agentEmail,
                    ]);

                    if ($userId) {
                        return $userId;
                    }
                }

                Logger::log([
                    'event' => 'bitrix.user.not.found.by.email',
                    'filter' => $filter,
                    'owner_name' => $ownerName,
                    'agent_email' => $agentEmail
                ]);
            }

            // Nothing found with either propertyReference or listingId
            return null;
        } catch (\Exception $e) {
            Logger::log([
                'event' => 'get.responsible.person.error',
                'error' => $e->getMessage(),
                'reference' => $propertyReference,
                'listingId' => $listingId
            ]);
            return null;
        }
    }
}
