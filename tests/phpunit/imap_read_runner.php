<?php

/** Run real IMAP reads against a scripted socket peer in an isolated process. */

define('IMAP_TEST', true);
require __DIR__.'/bootstrap.php';
require_once APP_PATH.'modules/imap/hm-imap.php';

final class Hm_IMAP_Read_Fixture extends Hm_IMAP {
    public int $reads = 0;

    /** @param resource $socket Client end of the scripted transport. */
    public function __construct($socket) {
        parent::__construct();
        $this->handle = $socket;
        $this->state = 'connected';
    }

    protected function fgets($len = false, bool $requireLine = false) {
        if (++$this->reads > 16) {
            throw new RuntimeException('IMAP read did not stop after the scripted reply ended');
        }
        return parent::fgets($len, $requireLine);
    }
}

/** Capture cookie notifications and session data for mailbox handlers. */
final class Hm_IMAP_Read_Session extends Hm_Mock_Session {
    public function dump() { return $this->data; }
    public function secure_cookie($request, $name, $value, $path='', $domain='') {
        $this->set($name, json_decode(base64_decode($value), true));
        return true;
    }
}

function folderStatusOutput($handler, $config): array {
    $json = (new Hm_Format_JSON($config))->content(
        ['folder_status' => $handler->get('folder_status')],
        ['folder_status' => [FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY]]
    );
    return ['has_status' => isset(json_decode($json)->folder_status), 'json' => $json];
}

/** Keep mailbox actions on the same socket, with an in-memory session and destination. */
function runMailboxRead(Hm_IMAP $imap, string $operation): array {
    require_once APP_PATH.'modules/core/hm-mailbox.php';
    require_once APP_PATH.'modules/core/message_functions.php';
    require_once APP_PATH.'modules/imap/functions.php';
    if ($operation === 'combined-login') {
        $imap->authenticate('testuser', 'testpass');
        $operation = 'combined';
    } else {
        $imap->selected_mailbox = ['name' => 'INBOX'];
        $imap->state = 'selected';
    }
    $config = new Hm_Mock_Config();
    $session = new Hm_IMAP_Read_Session();
    $mailbox = new Hm_Mailbox('src', $config, $session, ['id' => 'src', 'type' => 'imap', 'server' => 'imap.example.org']);
    $mailbox->set_connection($imap);
    if ($operation === 'remove') {
        return ['result' => $mailbox->remove_attachment('INBOX', 1, '1')];
    }
    if ($operation === 'download') {
        ob_start();
        $mailbox->stream_message_part('INBOX', 1, '1', static function () {});
        return ['download' => ob_get_clean()];
    }
    if ($operation === 'raw') {
        $body = $mailbox->get_message_content('INBOX', 1);
        return ['body' => $body, 'headers' => $body === null ? $mailbox->get_message_headers('INBOX', 1) : null];
    }
    if ($operation === 'snooze') {
        return ['result' => snooze_message($mailbox, 1, 'INBOX', 'X-Snoozed: tomorrow')];
    }
    if ($operation === 'scheduled') {
        require_once APP_PATH.'modules/smtp/functions.php';
        require_once APP_PATH.'modules/smtp/hm-smtp.php';
        require_once APP_PATH.'modules/smtp/hm-mime-message.php';
        require_once APP_PATH.'modules/profiles/hm-profiles.php';
        $config->set('profiles', [['id' => 'profile', 'server' => 'imap.example.org', 'smtp_id' => 'out']]);
        $handler = (object) ['session' => $session, 'user_config' => $config];
        Hm_Profiles::init($handler);
        $smtp = new class {
            public array $messages = [];
            public function authed() { return true; }
            public function send_message($from, $to, $message, $receipt) {
                $this->messages[] = $message;
                return false;
            }
        };
        Hm_SMTP_List::init($config, $session);
        Hm_SMTP_List::add(['id' => 'out']);
        Hm_SMTP_List::edit('out', ['object' => $smtp]);
        $sent = send_scheduled_message($handler, $mailbox, 'INBOX', 1, true);
        return ['calls' => count($smtp->messages), 'message' => $smtp->messages[0] ?? null, 'sent' => $sent];
    }
    Hm_IMAP_List::init($config, $session);
    Hm_IMAP_List::add(['id' => 'src', 'name' => 'Source']);
    Hm_IMAP_List::edit('src', ['object' => $mailbox]);
    $folder = bin2hex('INBOX');
    if ($operation === 'copy') {
        $destination = new class {
            public array $messages = [];
            public function authed() { return true; }
            public function store_message($folder, $message, $seen) {
                $this->messages[] = $message;
                return count($this->messages);
            }
        };
        Hm_IMAP_List::add(['id' => 'dest']);
        Hm_IMAP_List::edit('dest', ['object' => $destination]);
        $result = imap_move_different_server(['src' => [$folder => [1]]], 'copy', ['imap', 'dest', $folder], false);
        return ['writes' => count($destination->messages), 'message' => $destination->messages[0] ?? null, 'moved' => $result['moved']];
    }
    require_once APP_PATH.'modules/imap/handler_modules.php';
    $request = new Hm_Mock_Request('HTTP');
    $request->get = ['list_path' => 'imap_src_'.$folder, 'uid' => '1'];
    $request->post = ['imap_server_id' => 'src', 'imap_msg_uid' => '1', 'folder' => $folder];
    $parent = (object) ['session' => $session, 'request' => $request, 'cache' => false, 'site_config' => $config, 'user_config' => $config];
    if ($operation === 'source') {
        require_once APP_PATH.'modules/imap/output_modules.php';
        $request->get = ['imap_server_id' => 'src', 'imap_msg_uid' => '1', 'imap_folder' => $folder];
        $handler = new Hm_Handler_imap_message_source($parent, '');
        $handler->process();
        $page = new Hm_Output_imap_message_source($handler->module_output(), []);
        $html = $page->output_content('Hm_Format_HTML5', []);
        preg_match('~<pre class="msg_source">(.*?)</pre>~s', $html, $matches);
        return [
            'source' => $matches[1] ?? null,
            'download' => str_contains($html, 'handleDownloadMsgSource'),
            'copy' => str_contains($html, 'handleCopyMsgSource'),
            'warning' => str_contains($html, 'role="alert"'),
        ];
    }
    if ($operation === 'special') {
        require_once APP_PATH.'modules/imap_folders/modules.php';
        $request->post['imap_service_name'] = 'other';
        $config->set('special_imap_folders', ['src' => ['sent' => 'Old', 'trash' => 'Bin']]);
        (new Hm_Handler_process_accept_special_folders($parent, ''))->process();
        return ['folders' => $config->get('special_imap_folders')['src']];
    }
    if (in_array($operation, ['tag', 'tag-hidden', 'tag-offline', 'tag-removed-offline'], true)) {
        require_once APP_PATH.'modules/tags/hm-tags.php';
        require_once APP_PATH.'modules/tags/handler_modules.php';
        Hm_IMAP_List::edit('src', ['user' => 'testuser']);
        $taggedFolders = ['src' => ['INBOX' => [1]]];
        if ($operation === 'tag-hidden') {
            Hm_IMAP_List::edit('src', ['hide' => true]);
        } elseif ($operation !== 'tag') {
            Hm_IMAP_List::add(['id' => 'offline', 'name' => 'Offline', 'user' => 'testuser']);
            $offlineMailbox = new Hm_Mailbox('offline', $config, $session, ['type' => 'imap']);
            Hm_IMAP_List::edit('offline', ['object' => $offlineMailbox]);
            $taggedFolders['offline'] = ['INBOX' => [2]];
        }
        $config->set('tags', ['label' => ['server' => $taggedFolders]]);
        $config->set('tag_since_setting', '-1 week');
        Hm_Tags::init($parent);
        if ($operation === 'tag-removed-offline' && !Hm_Tags::removeMessage(2, 'label', 'offline', 'INBOX')) {
            throw new RuntimeException('Could not remove the last tagged message from the offline account');
        }
        $request->post['folder'] = 'label';
        $handler = new Hm_Handler_imap_tag_content($parent, '');
        $handler->process();
        $messages = $handler->get('imap_tag_data');
        $rows = $messages === null ? null : array_map(static function (array $message): array {
            return ['server_id' => $message['server_id'], 'uid' => $message['uid']];
        }, $messages);
        return folderStatusOutput($handler, $config) + ['rows' => $rows];
    }
    if (in_array($operation, ['page', 'combined', 'snoozed-list', 'search'], true)) {
        require_once APP_PATH.'modules/core/message_list_functions.php';
        $imap->supported_extensions = ['sort'];
        $request->post += ['imap_server_ids' => 'src', 'imap_folder_ids' => $folder, 'list_path' => 'combined_inbox'];
        $request->get['search_terms'] = 'example';
        $handler = match ($operation) {
            'combined', 'snoozed-list' => new Hm_Handler_imap_message_list($parent, '', ['list_path' => $operation === 'snoozed-list' ? 'snoozed' : 'combined_inbox']),
            'search' => new Hm_Handler_imap_search($parent, ''),
            default => new Hm_Handler_imap_folder_page($parent, ''),
        };
        $handler->process();
        return folderStatusOutput($handler, $config) + ['page' => $handler->get('imap_mailbox_page')];
    }
    if ($operation === 'expand') {
        $parent->cache = new Hm_Mock_Config();
        $request->post['folder'] = '';
        $handler = new Hm_Handler_imap_folder_expand($parent, '');
        $handler->process();
        $folders = $handler->get('imap_expanded_folder_data');
        return [
            'cached' => (bool) $parent->cache->get('imap_folders_imap_src_'),
            'folders' => $folders === null ? null : array_keys($folders),
        ];
    }
    if ($operation === 'archive' || $operation === 'batch') {
        $config->set('original_folder_setting', true);
        $config->set('special_imap_folders', ['src' => ['archive' => 'Archive']]);
        $config->set('imap_servers', ['src' => ['id' => 'src', 'name' => 'Source']]);
        if ($operation === 'archive') {
            (new Hm_Handler_imap_archive_message($parent, ''))->process();
            $messages = $session->get('hm_msgs');
            return ['reported' => end($messages)['type']];
        }
        $request->post['action_type'] = 'archive';
        $request->post['message_ids'] = 'imap_src_1_'.$folder.',imap_src_2_'.bin2hex('Sent');
        $handler = new Hm_Handler_imap_message_action($parent, '');
        $handler->process();
        return ['moved' => $handler->get('move_count')];
    }
    if ($operation === 'reply') {
        require_once APP_PATH.'modules/smtp/functions.php';
        $request->get['reply'] = '1';
    }
    $handler = $operation === 'reply' ? new Hm_Handler_imap_store_reply_details($parent, '') : new Hm_Handler_imap_message_content($parent, '');
    $handler->process();
    if ($operation === 'view') {
        require_once APP_PATH.'modules/pgp/modules.php';
        $pgp = new Hm_Handler_pgp_message_check($parent, '', $handler->module_output());
        $pgp->process();
    }
    return folderStatusOutput($handler, $config) + [
        'cached' => (bool) $session->get('reply_details_imap_src_'.$folder.'_1'),
        'text' => $handler->get('msg_text'),
        'pgp' => isset($pgp) ? $pgp->get('pgp_msg_part') : null,
        'error' => $handler->get('imap_compose_error', null),
    ];
}

/** Exercise a public IMAP operation against bytes from a real socket. */
function runImapReadCase(array $input): array {
    $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($sockets === false) {
        throw new RuntimeException('Could not create the IMAP socket pair');
    }
    [$client, $peer] = $sockets;
    try {
        $imap = new Hm_IMAP_Read_Fixture($client);
        $reply = str_replace('{{INTERNALDATE}}', date('d-M-Y H:i:s O'), $input['reply']);
        if (!stream_set_timeout($client, 0, 100000) || fwrite($peer, $reply) !== strlen($reply)) {
            throw new RuntimeException('Could not prepare the scripted IMAP reply');
        }
        switch ($input['end'] ?? 'eof') {
            case 'eof':
                stream_socket_shutdown($peer, STREAM_SHUT_WR);
                break;
            case 'closed':
                fclose($client);
                break;
            case 'nonblocking':
                stream_set_blocking($client, false);
                break;
        }

        $observed = [];
        switch ($input['operation']) {
            case 'response':
                $imap->send_command("NOOP\r\n");
                $observed['result'] = $imap->get_response($input['max'] ?? false, empty($input['raw']), $input['line_length'] ?? 8192);
                break;
            case 'special-list':
                $observed['folders'] = $imap->get_special_use_mailboxes('sent');
                break;
            case 'list':
                $imap->get_capability();
                $observed['folders'] = array_keys($imap->get_mailbox_list(children_capability: false));
                $observed['cached'] = isset($imap->dump_cache('array')['LIST']);
                break;
            case 'create':
                $observed['result'] = $imap->create_mailbox('Archive');
                break;
            case 'rename':
                $observed['result'] = $imap->rename_mailbox('Archive', 'Old');
                break;
            case 'delete':
                $observed['result'] = $imap->delete_mailbox('Archive');
                break;
            case 'fetch':
                $imap->selected_mailbox = ['name' => 'INBOX'];
                $max = $input['max'] ?? false;
                $observed['body'] = $imap->get_message_content(1, '1', $max, $input['structure'] ?? false);
                $observed['cached'] = $imap->dump_cache('array') !== [];
                if ($observed['cached'] && !empty($input['repeat'])) {
                    $observed['repeated_body'] = $imap->get_message_content(1, '1', $max, false);
                }
                break;
            case 'headers':
                $observed['result'] = $imap->get_message_list([1]);
                break;
            case 'source':
            case 'raw':
            case 'remove':
            case 'snoozed-list':
            case 'tag':
            case 'tag-hidden':
            case 'tag-offline':
            case 'tag-removed-offline':
            case 'combined-login':
            case 'combined':
            case 'search':
            case 'page':
            case 'special':
            case 'expand':
            case 'archive':
            case 'batch':
            case 'copy':
            case 'view':
            case 'reply':
            case 'snooze':
            case 'scheduled':
            case 'download':
                $observed = runMailboxRead($imap, $input['operation']);
                break;
            case 'stream':
                $observed['size'] = $imap->start_message_stream(1, '1');
                if ($observed['size'] !== false) {
                    $observed['chunks'] = [$imap->read_stream_line(), $imap->read_stream_line()];
                }
                break;
            case 'append':
                $observed['result'] = $imap->append_start('INBOX', 4);
                break;
            case 'logout':
                $imap->disconnect();
                $observed['responses'] = $imap->show_debug(true, true, true)['responses'];
                break;
            case 'cram':
                $imap->no_caps = $input['no_caps'] ?? true;
                $imap->auth = 'cram-md5';
                $observed['result'] = $imap->authenticate('testuser', 'testpass');
                break;
            default:
                throw new LogicException('Unknown IMAP fixture operation: '.$input['operation']);
        }
        $observed['state'] = $imap->state;
        $observed['reads'] = $imap->reads;
        $observed['closed'] = !is_resource($client);
        stream_set_blocking($peer, false);
        $observed['wire'] = stream_get_contents($peer);
        if ($input['operation'] === 'cram') {
            $observed['answered'] = (bool) preg_match('/AUTHENTICATE CRAM-MD5\r\n[A-Za-z0-9+\/=]+\r\n/', $observed['wire']);
        }
        return $observed;
    } finally {
        if (is_resource($client)) {
            fclose($client);
        }
        fclose($peer);
    }
}

echo json_encode(runImapReadCase(json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR);
