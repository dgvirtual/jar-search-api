<?php

namespace Tests\Unit;

use App\Libraries\Mailer;
use CodeIgniter\Email\Email;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Tests of the HTML envelope the mailer puts around every message.
 *
 * @internal
 */
final class MailerTest extends CIUnitTestCase
{
    public function testLineBreaksOfAPlainTextReportSurviveTheHtmlEnvelope(): void
    {
        $email  = $this->capturingEmail();
        $mailer = new Mailer($email);

        $sent = $mailer->toAdmin(
            'scrapit išvestis',
            "Viso nesutvarkytais pavadinimais: 137062\r\nGautų pavadinimų: 30042\r\n\r\n=====\r\n\r\ntitle=uab limit=40"
        );

        $this->assertTrue($sent);

        $body = $email->bodies[0];

        // In HTML a line break is white space: without <br> the whole nightly
        // report arrives as one long line in the mail client.
        $this->assertStringContainsString('Viso nesutvarkytais pavadinimais: 137062<br>', $body);
        $this->assertStringContainsString('Gautų pavadinimų: 30042<br>', $body);
        $this->assertStringContainsString('title=uab limit=40', $body);
    }

    public function testTheHtmlOfASubscriberMessageIsLeftAlone(): void
    {
        $email  = $this->capturingEmail();
        $mailer = new Mailer($email);

        $mailer->to(
            'someone@example.com',
            'Prenumerata',
            '<p>Patvirtinti: <a href="https://jar.lapas.info/subscribe?verify=abc">nuoroda</a></p>'
        );

        $body = $email->bodies[0];

        $this->assertStringContainsString(
            '<a href="https://jar.lapas.info/subscribe?verify=abc">nuoroda</a>',
            $body
        );
        $this->assertStringNotContainsString('&lt;', $body);
    }

    /**
     * Mailer around an Email object that records what would have been sent.
     */
    private function capturingEmail(): Email
    {
        return new class (config('Email')) extends Email {
            /** @var list<string> */
            public array $bodies = [];

            public function send($autoClear = true)
            {
                $this->bodies[] = $this->body;

                if ($autoClear) {
                    $this->clear();
                }

                return true;
            }
        };
    }
}
