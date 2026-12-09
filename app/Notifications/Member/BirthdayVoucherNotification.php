<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Purpose:
 * Congratulates a member on their birthday and delivers their personal,
 * single-use birthday voucher. Sent by BirthdayRewardService.
 */

namespace App\Notifications\Member;

use App\Models\Member;
use App\Models\Voucher;
use App\Traits\SafeMemberNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

class BirthdayVoucherNotification extends Notification implements ShouldQueue
{
    use Queueable, SafeMemberNotification;

    public function __construct(
        public Voucher $voucher
    ) {}

    public function via(object $notifiable): array
    {
        $channels = ['database']; // Always send to database for in-app notifications

        // Only send email if member can receive it (not anonymous, accepts emails)
        if ($notifiable instanceof Member && $this->canSendToMember($notifiable)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $title = $this->voucher->title ?: $this->voucher->name;
        $code = $this->voucher->code;
        $value = $this->voucher->formatted_value;
        $validUntil = $this->voucher->valid_until?->translatedFormat('F j, Y');

        $mailFromAddress = config('default.mail_from_address');
        $partner = $this->voucher->loadMissing('club.partner')->club->partner;
        $business = $partner->getEmailSenderName();

        // Set URL defaults to use the notifiable's preferred locale
        set_url_locale_for_user($notifiable);

        $codeHtml = new HtmlString('<strong style="font-family: monospace; font-size: 18px; letter-spacing: 2px;">'.$code.'</strong>');

        $mail = (new MailMessage)
            ->theme('platform')
            ->from($mailFromAddress, $business)
            ->subject(trans('common.birthday_voucher_subject', ['business' => $business]))
            ->greeting(trans('common.birthday_voucher_greeting'))
            ->line(new HtmlString(trans('common.birthday_voucher_line_1', [
                'business' => '<strong>'.e($business).'</strong>',
                'title' => '<strong>'.$title.'</strong>',
            ])))
            ->line(new HtmlString(trans('common.birthday_voucher_line_2', [
                'code' => $codeHtml,
                'value' => '<strong>'.$value.'</strong>',
            ])))
            ->action(trans('common.view_voucher'), route('member.voucher', ['voucher_id' => $this->voucher->id]))
            ->salutation(trans('common.salutation'));

        if ($validUntil) {
            $mail->line(trans('common.birthday_voucher_valid_until', ['date' => $validUntil]));
        }

        $replyTo = $partner->getEmailReplyTo();
        if ($replyTo) {
            $mail->replyTo($replyTo);
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'birthday_voucher',
            'voucher_id' => $this->voucher->id,
            'voucher_code' => $this->voucher->code,
            'voucher_title' => $this->voucher->title,
            'voucher_value' => $this->voucher->formatted_value,
        ];
    }
}
