<?php

use PHPUnit\Framework\TestCase;

final class NotifyTest extends TestCase
{
    public function testWebhookPayloads(): void
    {
        [$headers, $body] = notify_webhook_payload('ntfy', 'vm_crashed', 'Machine wąż crashed', "line 1\nline 2");
        $this->assertContains('Title: Machine w??? crashed', array_map(fn($h) => preg_replace('/\?+/', '???', $h), $headers), 'ASCII headers');
        $this->assertContains('Priority: high', $headers);
        $this->assertSame("line 1\nline 2", $body);

        [, $body] = notify_webhook_payload('slack', 'update', 'T', 'M');
        $this->assertSame(['text' => "*T*\nM"], json_decode($body, true));

        [, $body] = notify_webhook_payload('teams', 'update', 'T', 'M');
        $card = json_decode($body, true)['attachments'][0];
        $this->assertSame('application/vnd.microsoft.card.adaptive', $card['contentType']);
        $this->assertSame(['T', 'M'], array_column($card['content']['body'], 'text'));

        [, $body] = notify_webhook_payload('discord', 'update', 'T', str_repeat('x', 3000));
        $this->assertLessThanOrEqual(1900, mb_strlen(json_decode($body, true)['content']));

        [, $body] = notify_webhook_payload('json', 'job_failed', 'T', 'M');
        $data = json_decode($body, true);
        $this->assertSame(['event', 'title', 'message', 'host', 'time'], array_keys($data));
        $this->assertSame('job_failed', $data['event']);
    }

    public function testMailMessage(): void
    {
        $mail = notify_mail_message('pvm@example.com', ['a@example.com', 'b@example.com'], 'Zażółć crashed', "Hello\n.hidden line\nend");
        $this->assertStringContainsString("To: a@example.com, b@example.com\r\n", $mail);
        $this->assertMatchesRegularExpression('/^Subject: =\?UTF-8\?B\?/m', $mail);
        $this->assertStringContainsString("\r\n..hidden line\r\n", $mail, 'dot stuffing');
        $this->assertStringNotContainsString("\n.hidden", str_replace("\r\n..", '', $mail));
    }

    public function testConditionsAreReportedOnce(): void
    {
        $this->assertSame(['a', 'b'], notify_new_conditions('test', ['a', 'b']));
        $this->assertSame([], notify_new_conditions('test', ['a', 'b']), 'still active: not again');
        $this->assertSame([], notify_new_conditions('test', ['b']), 'a cleared');
        $this->assertSame(['a'], notify_new_conditions('test', ['a', 'b']), 'a came back');
    }

    public function testChannelValidation(): void
    {
        $this->assertNull(notify_channel_problem('ntfy', 'https://ntfy.sh/topic', ['vm_crashed']));
        $this->assertNotNull(notify_channel_problem('ntfy', 'ftp://x', ['vm_crashed']));
        $this->assertNotNull(notify_channel_problem('slack', 'https://hooks.slack.com/x', []));
        $this->assertNotNull(notify_channel_problem('slack', 'https://hooks.slack.com/x', ['unknown']));
        $this->assertNotNull(notify_channel_problem('sms', 'https://x', ['vm_crashed']));
        $saved = $GLOBALS['smtp_host'];
        $GLOBALS['smtp_host'] = '';
        $this->assertNotNull(notify_channel_problem('email', 'a@example.com', ['vm_crashed']), 'no SMTP server');
        $GLOBALS['smtp_host'] = 'smtp.example.com';
        $this->assertNull(notify_channel_problem('email', 'a@example.com, b@example.com', ['vm_crashed']));
        $this->assertNotNull(notify_channel_problem('email', 'a@example.com, nope', ['vm_crashed']));
        $GLOBALS['smtp_host'] = $saved;
    }

    public function testChannelsStoreEvents(): void
    {
        $id = notify_channel_add('json', 'http://127.0.0.1:9/x', ['job_failed', 'update']);
        $channel = notify_channel_find($id);
        $this->assertSame(['job_failed', 'update'], $channel['events']);
        // an event nobody subscribes to is not sent; a subscribed one fails (closed port) and is recorded
        $this->assertSame(0, notify_event('vm_crashed', 'T', 'M'));
        $this->assertSame(0, notify_event('update', 'T', 'M'));
        $this->assertStringStartsWith('error: ', notify_channel_find($id)['last_status']);
        notify_channel_delete($id);
        $this->assertNull(notify_channel_find($id));
    }
}
