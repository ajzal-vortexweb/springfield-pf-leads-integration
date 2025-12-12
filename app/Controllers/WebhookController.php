<?php

namespace App\Controllers;

use App\Core\Logger;
use App\Core\BitrixService;

class WebhookController
{
    public function handleWebhook()
    {
        header('Content-Type: application/json');

        $payload = json_decode(file_get_contents("php://input"), true);
        Logger::log(['event' => 'webhook.received', 'payload' => $payload]);

        if (!isset($payload['type'])) {
            http_response_code(400);
            echo json_encode(["error" => "Invalid payload. Missing type field"]);
            return;
        }

        switch ($payload['type']) {
            case 'lead.created':
                $this->handleLeadCreated($payload);
                break;
            case 'lead.updated':
                $this->handleLeadUpdated($payload);
                break;
            case 'lead.assigned':
                $this->handleLeadAssigned($payload);
                break;
            default:
                Logger::log(['event' => 'webhook.unknown_event', 'payload' => $payload]);
                http_response_code(400);
                echo json_encode(["error" => "Unknown event type"]);
        }
    }

    private function handleLeadCreated($data)
    {
        try {
            $service = new BitrixService();

            $sender = $data['payload']['sender'] ?? null;
            if (!$sender || empty($sender['contacts'])) {
                throw new \Exception("Missing sender contact details");
            }

            $bitrixContactId = $service->createContact($sender);
            if (!$bitrixContactId) {
                throw new \Exception("Error creating Bitrix contact");
            }

            $bitrixLeadId = $service->createLead($data, $bitrixContactId);
            if (!$bitrixLeadId) {
                throw new \Exception("Error creating Bitrix lead");
            }

            Logger::log([
                'event' => 'lead.created',
                'bitrix_contact_id' => $bitrixContactId,
                'bitrix_lead_id' => $bitrixLeadId
            ]);

            echo json_encode([
                "status" => "lead created processed",
                "bitrix_contact_id" => $bitrixContactId,
                "bitrix_lead_id" => $bitrixLeadId
            ]);
        } catch (\Exception $e) {
            http_response_code(500);
            Logger::log(['event' => 'lead.created.error', 'error' => $e->getMessage()]);
            echo json_encode(["error" => $e->getMessage()]);
        }
    }

    private function handleLeadUpdated($data)
    {
        Logger::log(['event' => 'lead.updated', 'data' => $data]);
        echo json_encode(["status" => "lead updated processed"]);
    }

    private function handleLeadAssigned($data)
    {
        Logger::log(['event' => 'lead.assigned', 'data' => $data]);
        echo json_encode(["status" => "lead assigned processed"]);
    }
}
