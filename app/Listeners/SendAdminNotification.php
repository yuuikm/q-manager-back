<?php

namespace App\Listeners;

use App\Events\CourseEnrollmentSubmitted;
use App\Events\DocumentPurchaseSubmitted;
use App\Events\LeadSubmitted;
use App\Services\AdminNotifier;

class SendAdminNotification
{
    public function __construct(private readonly AdminNotifier $notifier)
    {
    }

    public function handle(LeadSubmitted|CourseEnrollmentSubmitted|DocumentPurchaseSubmitted $event): void
    {
        $notification = match (true) {
            $event instanceof LeadSubmitted => $this->notifier->forLead($event->lead),
            $event instanceof CourseEnrollmentSubmitted => $this->notifier->forEnrollment($event->enrollment),
            $event instanceof DocumentPurchaseSubmitted => $this->notifier->forDocumentPurchase($event->purchase),
        };

        $this->notifier->notifyAfterResponse($notification);
    }
}
