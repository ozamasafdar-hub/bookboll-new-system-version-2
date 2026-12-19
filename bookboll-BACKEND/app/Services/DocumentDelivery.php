<?php

namespace App\Services;

use App\Models\{CustomerDocument, Payment, PaymentRefund, ProviderMemberPayment};
use Illuminate\Support\Facades\{DB,Mail};

final class DocumentDelivery
{
    public function __construct(private CustomerDocuments $documents) {}

    public function recipient(CustomerDocument $doc): ?string
    {
        $email = $doc->snapshot['email'] ?? null;
        if ($email==='walkin@bookboll.local' && $doc->customer_id) {
            $email=\App\Models\User::whereKey($doc->customer_id)->value('email');
        }
        if (!$email || !filter_var($email,FILTER_VALIDATE_EMAIL) || preg_match('/\.(?:local|invalid|test)$/i',$email)) return null;
        return $email;
    }

    public function send(CustomerDocument $doc, bool $attach=false): bool
    {
        $to = $this->recipient($doc);
        abort_unless($to,422,'No customer email is on file for this document.');
        $d = $doc->snapshot;
        $url = $doc->link();
        $notice = $this->documents->status($doc);
        $sent = Mail::send('documents.email',compact('doc','d','url','notice'),function ($mail) use ($doc,$to,$d,$attach) {
            $mail->to($to)->subject('Bookboll · '.$d['title'].' · '.$doc->reference);
            if ($attach) $mail->attachData($this->documents->bytes($doc),$doc->reference.'.pdf',['mime'=>'application/pdf']);
        });
        if ($sent) $doc->forceFill(['emailed_at'=>now()])->save();
        return (bool)$sent;
    }

    // Capture only real payment transitions, after all related rows have committed.
    // Read-only historical lookups must never send email.
    public function capture(string $kind,int $id): void
    {
        $outbox = app(NotificationOutbox::class);
        $intent = $outbox->stageDocument($kind,$id);
        DB::afterCommit(function () use ($outbox,$intent) {
            // Snapshot immediately when possible. The scheduler also sees the
            // intent if this request stops between commit and preparation.
            try {
                $outbox->attempt($intent);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    public function prepare(string $kind, int $id): void
    {
        if ($kind==='member') {
            $receipt = ProviderMemberPayment::find($id);
            if (!$receipt || $receipt->voided_at) return;
            $doc = $this->documents->member($receipt);
            if ($receipt->collection_reference) return; // one checkout receipt, not one email per period
        } elseif ($kind==='refund') {
            $refund = PaymentRefund::find($id);
            if (!$refund || $refund->status!=='succeeded') return;
            $payment = Payment::find($refund->source_payment_id);
            if (!$payment) return;
            $doc = $this->documents->payment($payment,$refund);
        } else {
            $payment = Payment::find($id);
            if (!$payment || $payment->status!=='paid' || !$this->documents->eligible($payment)) return;
            $doc = $this->documents->payment($payment);
        }
        if (!$doc->wasRecentlyCreated) return;
        $outbox = app(NotificationOutbox::class);
        if ($kind === 'payment' && $payment->booking) {
            $outbox->booking($payment->booking,'payment_receipt',$payment);
        }
        if ($this->recipient($doc)) $outbox->document($doc);
    }
}
