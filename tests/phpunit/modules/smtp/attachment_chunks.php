<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Clear Chunks and the settings counter must stay inside the current
 * user's attachment directory. Assembled files must not be deleted.
 *
 * These tests load modules/smtp/modules.php, which defines Hm_SMTP_List.
 * Other suites already define a mock of that class via helpers.php in this
 * process, so this class must run isolated with global state discarded.
 *
 * @runClassInSeparateProcess
 * @preserveGlobalState disabled
 */
class Hm_Test_Smtp_Attachment_Chunks extends TestCase {

    private $attachment_dir;
    private $alice_dir;
    private $bob_dir;

    public function setUp(): void {
        require_once APP_PATH.'modules/smtp/modules.php';
        $this->attachment_dir = sys_get_temp_dir().'/cypht-chunk-test-'.bin2hex(random_bytes(8));
        mkdir($this->attachment_dir, 0700, true);
        $this->alice_dir = user_attachment_dir($this->attachment_dir, 'alice');
        $this->bob_dir = user_attachment_dir($this->attachment_dir, 'bob');
        mkdir($this->alice_dir, 0700, true);
        mkdir($this->bob_dir, 0700, true);
    }

    public function tearDown(): void {
        if (is_dir($this->attachment_dir)) {
            $this->rrmdir($this->attachment_dir);
        }
    }

    public static function interruptedDownloads(): array {
        return PolicyCases::forPolicy('imap-compose-attachment-download');
    }

    #[DataProvider('interruptedDownloads')]
    public function test_interrupted_imap_download_leaves_other_compose_files_alone(array $case) {
        require_once APP_PATH.'modules/imap/hm-imap.php';
        $invoice = $this->alice_dir.'/invoice.pdf';
        $details = $this->alice_dir.'/details.pdf';
        file_put_contents($invoice, $case['input']['invoice']);
        $mailbox = new class($invoice, $case['input']) {
            public function __construct(private string $invoice, private array $input) {}

            public function authed() { return true; }
            public function get_message_headers() { return ['From' => 'from@example.org']; }
            public function get_structured_message() {
                $parts = [];
                foreach (['0.2' => 'invoice.pdf', '0.3' => 'details.pdf'] as $id => $name) {
                    $parts[$id] = ['attributes' => ['name' => $name], 'size' => 10, 'type' => 'application', 'subtype' => 'pdf'];
                }
                return [[['subs' => $parts]], [], 'Hello', 1];
            }

            public function get_message_content($folder, $uid, $part) {
                if ($part === '0.2') {
                    return 'first part';
                }
                TestCase::assertSame($this->input['invoice'], file_get_contents($this->invoice));
                if ($this->input['replacement'] !== null) {
                    file_put_contents($this->invoice, $this->input['replacement']);
                }
                return null;
            }
        };
        $config = new Hm_Mock_Config();
        $config->mods = ['imap', 'smtp'];
        $config->set('attachment_dir', $this->attachment_dir);
        $session = new Hm_Mock_Session();
        $session->set('username', 'alice');
        Hm_IMAP_List::init($config, $session);
        Hm_IMAP_List::add(['id' => 'src']);
        Hm_IMAP_List::edit('src', ['object' => $mailbox]);
        $request = new Hm_Mock_Request('HTTP');
        $request->get = ['list_path' => 'imap_src_'.bin2hex('INBOX'), 'uid' => '1', 'forward' => 1];
        $parent = (object) ['session' => $session, 'request' => $request, 'cache' => false, 'site_config' => $config, 'user_config' => $config];
        $handler = new Hm_Handler_load_smtp_is_imap_forward($parent, '');
        $handler->process();
        $this->assertSame([], $session->get('uploaded_files'));
        $this->assertSame($case['expected']['invoice'], file_get_contents($invoice));
        $this->assertFileDoesNotExist($details);
        $form = new Hm_Output_compose_form_start($handler->module_output(), []);
        $html = $form->output_content('Hm_Format_HTML5', []);
        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('No attachments were added', $html);
    }

    public static function failedComposeCases(): array {
        return PolicyCases::forPolicy('imap-failed-compose');
    }

    #[DataProvider('failedComposeCases')]
    public function test_failed_imap_compose_does_not_turn_into_a_reply(array $case) {
        require_once APP_PATH.'modules/core/functions.php';
        require_once APP_PATH.'modules/core/message_functions.php';
        $input = $case['input'];
        $expected = $case['expected'];
        $form = new Hm_Output_compose_form_content([
            'imap_compose_error' => 'Could not open the IMAP draft. No attachments were added.',
            'compose_draft_id' => $input['draft_id'],
            'list_path' => $input['path'],
            'uid' => $input['uid'],
            'reply_type' => $input['reply_type'] ?? '',
            'reply_details' => ($input['cached_message'] ?? true) ? [
                'msg_headers' => ['From' => $input['from'], 'To' => $input['to'], 'Subject' => $input['subject']],
                'msg_text' => $input['body'],
                'msg_struct' => ['type' => 'text', 'subtype' => 'plain'],
            ] : [],
            'smtp_servers' => [],
            'compose_profiles' => [],
        ], []);
        $html = $form->output_content('Hm_Format_HTML5', []);
        $this->assertStringContainsString('value="'.$expected['recipient'].'" name="compose_to"', $html);
        $this->assertStringContainsString('name="draft_id" value="'.$expected['draft_id'].'"', $html);
        $this->assertStringContainsString('name="compose_msg_uid" value="'.$expected['uid'].'"', $html);
        $this->assertStringContainsString('name="compose_msg_path" value="'.$expected['path'].'"', $html);
        $this->assertSame($expected['cached_subject'], str_contains($html, $input['subject']));
        $this->assertSame($expected['cached_body'], str_contains($html, $input['body']));
    }

    public static function composeAttachmentCases(): array {
        return PolicyCases::forPolicy('compose-attachment-ownership');
    }

    #[DataProvider('composeAttachmentCases')]
    public function test_compose_renders_only_its_own_attachments(array $case): void {
        require_once APP_PATH.'modules/core/functions.php';
        require_once APP_PATH.'modules/core/message_functions.php';
        require_once APP_PATH.'modules/imap/hm-imap.php';

        $input = $case['input'];
        $file = ['name' => $input['attachment'], 'type' => 'application/pdf', 'size' => 10];
        $files = [1 => [$file]];
        $config = new Hm_Mock_Config();
        $config->set('attachment_dir', $this->attachment_dir);
        $session = new Hm_Mock_Session();
        $session->set('uploaded_files', $files);
        $request = new Hm_Mock_Request('HTTP');
        $output = ['smtp_servers' => [], 'compose_profiles' => []];

        if ($input['action'] === 'open-draft') {
            $session->set('compose_drafts', [1 => ['draft_subject' => 'Saved draft']]);
            $request->get = ['draft_id' => '1'];
        } else {
            $request->get = ['list_path' => 'imap_src_'.bin2hex('INBOX'), 'uid' => '1', $input['action'] => 1];
            $output += $request->get;
            if ($input['interrupted']) {
                $output['imap_compose_error'] = 'Could not load the IMAP message.';
            } else {
                $output['reply_details'] = [
                    'msg_headers' => ['From' => 'sender@example.org', 'To' => 'reader@example.org', 'Subject' => 'Original'],
                    'msg_text' => 'Original message',
                    'msg_struct' => ['type' => 'text', 'subtype' => 'plain'],
                ];
            }
        }

        $parent = (object) ['session' => $session, 'request' => $request, 'cache' => false, 'site_config' => $config, 'user_config' => $config];
        $handler = new Hm_Handler_load_smtp_servers_from_config($parent, 'compose', $output);
        $handler->process();
        $form = new Hm_Output_compose_form_content($handler->module_output(), []);
        $html = $form->output_content('Hm_Format_HTML5', []);
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $controls = (new DOMXPath($document))->query('//input[@name="uploaded_files[]"]');
        $attachments = [];
        foreach ($controls as $control) {
            $attachments[] = $control->getAttribute('value');
        }

        $this->assertSame($case['expected']['attachments'], $attachments, $case['description']);
        $this->assertSame($files, $session->get('uploaded_files'));
    }

    public function test_user_attachment_dir_is_md5_child_of_base() {
        $this->assertSame($this->attachment_dir.DIRECTORY_SEPARATOR.md5('alice'), $this->alice_dir);
        $this->assertNotSame($this->alice_dir, $this->bob_dir);
        $this->assertFalse(user_attachment_dir($this->attachment_dir, ''));
        $this->assertFalse(user_attachment_dir($this->attachment_dir, false));
        $this->assertFalse(user_attachment_dir('', 'alice'));
    }

    public function test_count_only_includes_current_user_part_files() {
        $this->seedPausedUpload($this->alice_dir, 'chunks-alice-upload', 'big.bin', 2048);
        $this->seedPausedUpload($this->bob_dir, 'chunks-bob-upload', 'other.bin', 4096);
        file_put_contents($this->alice_dir.'/assembled.bin', str_repeat('A', 512));
        file_put_contents($this->alice_dir.'/orphan.part1', 'should-not-count');
        mkdir($this->attachment_dir.'/chunks-global', 0700, true);
        file_put_contents($this->attachment_dir.'/chunks-global/leaked.part1', 'global');

        list($alice_count, $alice_bytes) = count_user_attachment_chunk_parts($this->alice_dir);
        list($bob_count, $bob_bytes) = count_user_attachment_chunk_parts($this->bob_dir);

        $this->assertSame(1, $alice_count);
        $this->assertSame(2048, $alice_bytes);
        $this->assertSame(1, $bob_count);
        $this->assertSame(4096, $bob_bytes);
        $this->assertSame([0, 0], count_user_attachment_chunk_parts(false));
        $this->assertSame([0, 0], count_user_attachment_chunk_parts($this->attachment_dir.'/missing'));
    }

    public function test_clear_only_removes_current_user_chunk_dirs() {
        $this->seedPausedUpload($this->alice_dir, 'chunks-alice-upload', 'big.bin', 2048);
        $this->seedPausedUpload($this->alice_dir, 'chunks-alice-upload_UNUSED', 'stale.bin', 128);
        $this->seedPausedUpload($this->bob_dir, 'chunks-bob-upload', 'other.bin', 4096);
        file_put_contents($this->alice_dir.'/assembled.bin', 'keep-me');
        mkdir($this->attachment_dir.'/chunks-global', 0700, true);
        file_put_contents($this->attachment_dir.'/chunks-global/leaked.part1', 'global');

        foreach (user_attachment_chunk_dirs($this->alice_dir) as $chunk_dir) {
            rrmdir($chunk_dir);
        }

        $this->assertDirectoryDoesNotExist($this->alice_dir.'/chunks-alice-upload');
        $this->assertDirectoryDoesNotExist($this->alice_dir.'/chunks-alice-upload_UNUSED');
        $this->assertFileExists($this->alice_dir.'/assembled.bin');
        $this->assertSame('keep-me', file_get_contents($this->alice_dir.'/assembled.bin'));
        $this->assertDirectoryExists($this->bob_dir.'/chunks-bob-upload');
        $this->assertFileExists($this->bob_dir.'/chunks-bob-upload/other.bin.part1');
        $this->assertDirectoryExists($this->attachment_dir.'/chunks-global');
        $this->assertSame([0, 0], count_user_attachment_chunk_parts($this->alice_dir));
        $this->assertSame(1, count_user_attachment_chunk_parts($this->bob_dir)[0]);
    }

    public function test_settings_output_counts_parts_without_bool_typecast() {
        $this->seedPausedUpload($this->alice_dir, 'chunks-alice-upload', 'matt_test.pdf', 2048);
        $mod = new Hm_Output_attachment_setting(array('user_attachment_dir' => $this->alice_dir), array());
        $html = $mod->output_content('Hm_Format_HTML5', array());
        $this->assertStringContainsString('(1 Chunks) 2 KB', $html);
    }

    public function test_chunk_dirs_are_immediate_children_named_chunks() {
        mkdir($this->alice_dir.'/not-chunks', 0700, true);
        file_put_contents($this->alice_dir.'/not-chunks/x.part1', 'nope');
        mkdir($this->alice_dir.'/nested', 0700, true);
        mkdir($this->alice_dir.'/nested/chunks-hidden', 0700, true);
        file_put_contents($this->alice_dir.'/nested/chunks-hidden/y.part1', 'hidden');
        $this->seedPausedUpload($this->alice_dir, 'chunks-real', 'z.bin', 16);

        $dirs = user_attachment_chunk_dirs($this->alice_dir);
        $this->assertCount(1, $dirs);
        $this->assertSame($this->alice_dir.DIRECTORY_SEPARATOR.'chunks-real', $dirs[0]);
        $this->assertSame(1, count_user_attachment_chunk_parts($this->alice_dir)[0]);
    }

    private function seedPausedUpload($user_dir, $chunk_dirname, $filename, $bytes) {
        $dir = $user_dir.'/'.$chunk_dirname;
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/'.$filename.'.part1', str_repeat('x', $bytes));
    }

    private function rrmdir($dir) {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
