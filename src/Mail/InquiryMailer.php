<?php

namespace App\Mail;

use App\Booking\SlotFinder;
use App\Content\SiteCopy;
use App\Entity\Inquiry;
use App\Entity\InquiryCv;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Twig\Environment;

class InquiryMailer
{
    private const SUBJECTS = [
        'booking' => '[Datenflow] Terminbuchung',
        'karriere' => '[Datenflow] Bewerbung',
    ];

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly Environment $twig,
        #[Autowire(env: 'MAIL_FROM')] private readonly string $from,
        #[Autowire(env: 'MAIL_TO_CONTACT')] private readonly string $toContact,
        #[Autowire(env: 'MAIL_TO_KARRIERE')] private readonly string $toKarriere,
    ) {
    }

    /**
     * Internal notification for every inquiry; bookings additionally get a
     * confirmation mail to the client (in the language they used the site in).
     * Callers go through InquiryNotifier, which turns a failure into a flag.
     */
    public function send(Inquiry $inquiry, ?InquiryCv $cv = null, string $lang = 'de', ?string $meetLink = null): void
    {
        $email = $this->buildInternalNotification($inquiry, $meetLink);
        if ($cv !== null) {
            $email->attach($cv->getContent(), $cv->getFileName());
        }

        $isBooking = $inquiry->getType() === Inquiry::TYPE_BOOKING && $inquiry->getStartsAt() !== null;
        $invite = $isBooking ? $this->buildInvite($inquiry, $meetLink) : null;
        if ($invite !== null) {
            $email->addPart($invite);
        }

        // Both mails are attempted independently, so a failing internal mail
        // does not swallow the client's confirmation (and vice versa); the
        // first failure is rethrown afterwards so the caller can flag the row.
        $failure = null;
        try {
            $this->mailer->send($email);
        } catch (\Throwable $e) {
            $failure = $e;
        }

        if ($isBooking) {
            try {
                $this->mailer->send($this->buildConfirmation($inquiry, $lang, $meetLink)->addPart($invite));
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Staff notification carrying everything the visitor submitted. */
    private function buildInternalNotification(Inquiry $inquiry, ?string $meetLink): Email
    {
        $rows = [
            ['Name', $inquiry->getName()],
            ['E-Mail', $inquiry->getEmail()],
        ];
        if ($inquiry->getStartsAt() !== null) {
            $rows[] = ['Termin', $this->formatWhen($inquiry, 'de')];
            $rows[] = ['Art', $inquiry->getCallType() === 'video' ? 'Video (Google Meet)' : 'Telefon'];
            if ($inquiry->getCallType() === 'video') {
                $rows[] = ['Meet', $meetLink ?? ''];
            }
        }
        foreach ($inquiry->getPayload() as $key => $value) {
            $rows[] = [ucfirst(str_replace('_', ' ', $key)), (string) $value];
        }

        $lines = array_map(fn (array $row) => str_pad($row[0].':', 8).' '.$row[1], $rows);
        $lines[] = '';
        $lines[] = 'Nachricht:';
        $lines[] = $inquiry->getMessage();

        $subject = self::SUBJECTS[$inquiry->getType()].' von '.$inquiry->getName();

        return (new Email())
            ->from(Address::create($this->from))
            ->to($inquiry->getType() === 'karriere' ? $this->toKarriere : $this->toContact)
            ->replyTo(new Address($inquiry->getEmail(), $inquiry->getName()))
            ->subject($subject)
            ->text(implode("\n", $lines))
            ->html($this->renderInternal($subject, $subject, $rows, $inquiry->getMessage()));
    }

    /**
     * Cancellation notice for an admin-cancelled booking. The visitor's language
     * is not stored, so the client mail is bilingual (DE first, then EN).
     */
    public function sendCancellation(Inquiry $inquiry): void
    {
        $parts = [];
        $subjects = [];
        foreach (['de', 'en'] as $lang) {
            $t = SiteCopy::get($lang)['booking'];
            $subjects[] = $t['mail']['cancel_subject'];
            $parts[] = strtr($t['mail']['cancel_body'], [
                '{name}' => $inquiry->getName(),
                '{when}' => $this->formatWhen($inquiry, $lang),
            ]);
        }

        $subject = implode(' / ', $subjects);
        $this->mailer->send((new Email())
            ->from(Address::create($this->from))
            ->to(new Address($inquiry->getEmail(), $inquiry->getName()))
            ->replyTo($this->toContact)
            ->subject($subject)
            ->text(implode("\n\n----\n\n", $parts))
            ->html($this->renderClient($subject, $parts)));

        $internalSubject = '[Datenflow] Termin storniert: '.$inquiry->getName();
        $this->mailer->send((new Email())
            ->from(Address::create($this->from))
            ->to($this->toContact)
            ->subject($internalSubject)
            ->text('Der Termin am '.$inquiry->getStartsAt()->format('d.m.Y H:i').' mit '.$inquiry->getName().' ('.$inquiry->getEmail().') wurde storniert. Der Slot ist wieder frei.')
            ->html($this->renderInternal($internalSubject, 'Termin storniert', [
                ['Name', $inquiry->getName()],
                ['E-Mail', $inquiry->getEmail()],
                ['Termin', $this->formatWhen($inquiry, 'de')],
            ], 'Der Slot ist wieder frei.')));
    }

    /**
     * New confirmation for an admin-moved booking. Like the cancellation, the
     * visitor's language is not stored, so the mail is bilingual (DE, then EN).
     */
    public function sendReschedule(Inquiry $inquiry, ?string $meetLink): void
    {
        $parts = [];
        $subjects = [];
        foreach (['de', 'en'] as $lang) {
            $t = SiteCopy::get($lang)['booking'];
            $subjects[] = $t['mail']['reschedule_subject'];
            $parts[] = strtr($t['mail']['reschedule_body'], [
                '{name}' => $inquiry->getName(),
                '{when}' => $this->formatWhen($inquiry, $lang),
                '{type}' => $t['f']['call_opts'][$inquiry->getCallType()],
                '{extra}' => $this->buildExtraLine($inquiry, $t, $meetLink),
            ]);
        }

        // ponytail: SEQUENCE from the wall clock — monotonic across reschedules
        // without persisting a counter; upgrade to a stored counter if it ever matters.
        $invite = $this->buildInvite($inquiry, $meetLink, time());

        $subject = implode(' / ', $subjects);
        $this->mailer->send((new Email())
            ->from(Address::create($this->from))
            ->to(new Address($inquiry->getEmail(), $inquiry->getName()))
            ->replyTo($this->toContact)
            ->subject($subject)
            ->text(implode("\n\n----\n\n", $parts))
            ->html($this->renderClient($subject, $parts, $meetLink))
            ->addPart($invite));

        $rows = [
            ['Name', $inquiry->getName()],
            ['E-Mail', $inquiry->getEmail()],
            ['Neuer Termin', $this->formatWhen($inquiry, 'de')],
        ];
        if ($meetLink !== null) {
            $rows[] = ['Meet', $meetLink];
        }
        $internalSubject = '[Datenflow] Termin verschoben: '.$inquiry->getName();
        $this->mailer->send((new Email())
            ->from(Address::create($this->from))
            ->to($this->toContact)
            ->subject($internalSubject)
            ->text('Der Termin mit '.$inquiry->getName().' ('.$inquiry->getEmail().') wurde verschoben.'
                ."\nNeuer Termin: ".$this->formatWhen($inquiry, 'de')
                .($meetLink !== null ? "\nMeet: ".$meetLink : ''))
            ->html($this->renderInternal($internalSubject, 'Termin verschoben', $rows))
            ->addPart($invite));
    }

    private function buildConfirmation(Inquiry $inquiry, string $lang, ?string $meetLink): Email
    {
        $t = SiteCopy::get($lang)['booking'];

        $body = strtr($t['mail']['body'], [
            '{name}' => $inquiry->getName(),
            '{when}' => $this->formatWhen($inquiry, $lang),
            '{type}' => $t['f']['call_opts'][$inquiry->getCallType()],
            '{extra}' => $this->buildExtraLine($inquiry, $t, $meetLink),
        ]);

        return (new Email())
            ->from(Address::create($this->from))
            ->to(new Address($inquiry->getEmail(), $inquiry->getName()))
            ->replyTo($this->toContact)
            ->subject($t['mail']['subject'])
            ->text($body)
            ->html($this->renderClient($t['mail']['subject'], [$body], $inquiry->getCallType() === 'video' ? $meetLink : null, $lang));
    }

    /**
     * HTML twin of a client mail: the same text sections (one per language),
     * so the plain-text part stays a faithful fallback.
     *
     * @param string[] $sections
     */
    private function renderClient(string $subject, array $sections, ?string $meetLink = null, string $lang = 'de'): string
    {
        return $this->twig->render('email/client.html.twig', [
            'subject' => $subject,
            'sections' => $sections,
            'meetLink' => $meetLink,
            'lang' => $lang,
        ]);
    }

    /** @param list<array{string, string}> $rows label/value pairs */
    private function renderInternal(string $subject, string $heading, array $rows, string $message = ''): string
    {
        return $this->twig->render('email/internal.html.twig', [
            'subject' => $subject,
            'heading' => $heading,
            'rows' => $rows,
            'message' => $message,
        ]);
    }

    /**
     * iCalendar invite (METHOD:REQUEST) so Gmail & Co. render the appointment
     * as a real event. The UID is stable per booking; a higher SEQUENCE makes
     * mail clients move the existing event instead of creating a second one.
     */
    private function buildInvite(Inquiry $inquiry, ?string $meetLink, int $sequence = 0): DataPart
    {
        $utc = new \DateTimeZone('UTC');
        // startsAt is naive Europe/Berlin wall-clock time; pin the zone before converting.
        $start = new \DateTimeImmutable($inquiry->getStartsAt()->format('Y-m-d H:i'), new \DateTimeZone(SlotFinder::TZ));
        $stamp = fn (\DateTimeImmutable $d) => $d->setTimezone($utc)->format('Ymd\THis\Z');
        $ics = implode("\r\n", array_filter([
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Datenflow//Booking//DE',
            'METHOD:REQUEST',
            'BEGIN:VEVENT',
            'UID:booking-'.($inquiry->getId() ?? 0).'@datenflow.de',
            'SEQUENCE:'.$sequence,
            'DTSTAMP:'.$stamp(new \DateTimeImmutable()),
            'DTSTART:'.$stamp($start),
            'DTEND:'.$stamp($start->modify('+'.SlotFinder::SLOT_MINUTES.' minutes')),
            'SUMMARY:'.$this->escapeIcsText('Erstgespräch Datenflow: '.$inquiry->getName()),
            'LOCATION:'.$this->escapeIcsText($meetLink ?? 'Telefon'),
            $meetLink !== null ? 'URL:'.$meetLink : null,
            'ORGANIZER;CN=Datenflow:mailto:'.$this->toContact,
            'ATTENDEE;RSVP=TRUE:mailto:'.$inquiry->getEmail(),
            'STATUS:CONFIRMED',
            'END:VEVENT',
            'END:VCALENDAR',
        ]));

        $part = new DataPart($ics, 'einladung.ics', 'text/calendar');
        $part->getHeaders()->addParameterizedHeader('Content-Type', 'text/calendar', ['method' => 'REQUEST', 'charset' => 'utf-8']);

        return $part;
    }

    /**
     * RFC 5545 TEXT value: escapes \ , ; and turns line breaks into a literal \n,
     * so user input can never start a property line of its own in the invite.
     */
    private function escapeIcsText(string $value): string
    {
        $escaped = str_replace(["\r\n", "\r", "\n"], '\n', addcslashes($value, ',;\\'));

        return preg_replace('/[\x00-\x1F\x7F]/', '', $escaped);
    }

    /** Meet link for video calls, the client's phone number otherwise. */
    private function buildExtraLine(Inquiry $inquiry, array $t, ?string $meetLink): string
    {
        return $inquiry->getCallType() === 'video'
            ? strtr($t['mail']['extra_video'], ['{meet}' => (string) $meetLink])
            : strtr($t['mail']['extra_phone'], ['{phone}' => $inquiry->getPayload()['phone'] ?? '']);
    }

    /** "Montag, 07.09.2026, 10:00 Uhr" resp. "Monday, 07.09.2026, 10:00". */
    private function formatWhen(Inquiry $inquiry, string $lang): string
    {
        $t = SiteCopy::get($lang)['booking'];
        $at = $inquiry->getStartsAt();

        return strtr($t['mail']['when'], [
            '{weekday}' => $t['slot']['weekdays'][(int) $at->format('N') - 1],
            '{date}' => $at->format('d.m.Y'),
            '{time}' => $at->format('H:i'),
        ]);
    }
}
