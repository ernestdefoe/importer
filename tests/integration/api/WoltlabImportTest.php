<?php

namespace ErnestDefoe\Importer\Tests\integration\api;

use ErnestDefoe\Importer\Importers\WoltlabImporter;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\Test;

/**
 * A WoltLab Suite 6.2 forum with Burning Board and Conversations, built from
 * the rows and markup a real install stored (wbb.ernestdefoe.online, seeded
 * through WoltLab's own actions): the post bodies below are copied from it.
 *
 *   members  Ada (Suite's bcrypt), grace (WCF 1 sha1), Linus (a bare WCF 2
 *            double bcrypt), bannedbob (banned for good), pending_paula
 *            (address never confirmed)
 *   boards   General (category) › Announcements, Off-Topic › Games; Help ›
 *            Questions (best answers on), a link board, and Staff Room, closed
 *            to guests and members
 *   threads  a sticky welcome (412 views), a formatting showcase with a quote
 *            of post 4, a mention, a spoiler and code, a post with an image
 *            and a PDF attached, a poll, a question with a best answer, a
 *            staff thread, a deleted thread, a moved thread's stub, a deleted
 *            and an unapproved reply
 *   reacts   like, thanks, haha, confused and sad, and a custom picture
 *   talks    Ada ↔ Ernest (3 messages, the last unread by Ada), and Ernest,
 *            grace, Linus and Marie (Marie left), and grace's unsent draft
 */
class WoltlabImportTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private string $source;
    private string $dir;
    private PDO $pdo;

    /** WoltLab's own markup, as wbb.ernestdefoe.online stored it. */
    private const WELCOME = '<p><strong>Welcome!</strong> This board exists so the <em>Importer</em> has a real WoltLab Suite to read.</p><p><br></p><ul><li><u>formatting</u> of <woltlab-metacode data-name="s">most</woltlab-metacode> every kind</li></ul><p><br>Read the rules at <a href="https://example.org/rules">our rules page</a> :)</p>';
    private const SHOWCASE = '<p>Inline <kbd>code</kbd>, a <woltlab-metacode data-name="sub">sub</woltlab-metacode>.</p><p><br></p><pre data-file="" data-highlighter="php" data-line="1">&lt;?php
echo "Hello, &lt;world&gt; &amp; friends";</pre><p><br></p><woltlab-spoiler data-label="Ending"><p>The butler did it.</p></woltlab-spoiler><p><br></p><woltlab-metacode data-name="align" data-attributes="WyJjZW50ZXIiXQ=="><p>Centered</p></woltlab-metacode><p><woltlab-metacode data-name="media">https://www.youtube.com/watch?v=dQw4w9WgXcQ</woltlab-metacode></p>';
    private const QUESTION = '<p>Nice. One question: does the <em>table</em> survive?</p><p>And an email: <woltlab-metacode data-name="email" data-attributes="WyJsaW51c0BleGFtcGxlLm9yZyJd"></woltlab-metacode></p>';
    private const QUOTE = '<woltlab-quote data-author="Linus" data-link="http://wbb.ernestdefoe.online/forum/index.php?thread/2-formatting-showcase/&amp;postID=4#post4"><p>Nice. One question: does the <em>table</em> survive?</p></woltlab-quote><p><br>It should. Over to you, <woltlab-metacode data-name="user" data-attributes="WzRd">Linus</woltlab-metacode>.</p>';
    private const ATTACHED = '<p>Here it is:<br><woltlab-metacode data-name="attach" data-attributes="WyIxIiwibm9uZSIsInRydWUiXQ=="></woltlab-metacode><br>And the rules: <woltlab-metacode data-name="attach" data-attributes="WyIyIiwibm9uZSIsIjIiXQ=="></woltlab-metacode></p>';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYPj/HwADAgH/eL9GtQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-markdown', 'flarum-mentions', 'flarum-suspend', 'flarum-sticky', 'flarum-lock', 'flarum-nicknames', 'flarum-likes', 'flarum-messages', 'ernestdefoe-group-messages',
            'fof-reactions', 'fof-best-answer', 'fof-discussion-views', 'fof-polls', 'fof-upload', 'fof-signature', 'datlechin-birthdays', 'ernestdefoe-importer');
        $this->prepareDatabase(['users' => [$this->normalUser()]]);

        // The board's folder: an avatar and an image in the public file store, the PDF in the private one.
        $this->dir = sys_get_temp_dir().'/woltlab-'.bin2hex(random_bytes(4));
        $png = base64_decode(self::PNG);
        foreach (['_data/public/files/f5/6e/1-f56e01.png' => $png, '_data/public/files/15/74/3-157450.png' => $png, '_data/private/files/c8/96/4-c896da.bin' => "%PDF-1.4\n%%EOF\n"] as $path => $bytes) {
            @mkdir(dirname($this->dir.'/'.$path), 0777, true);
            file_put_contents($this->dir.'/'.$path, $bytes);
        }

        $this->source = tempnam(sys_get_temp_dir(), 'woltlab').'.sqlite';
        $this->pdo = new PDO('sqlite:'.$this->source);
        $t0 = 1700000000;
        $pw = [
            'Ada Lovelace' => 'Bcrypt:'.password_hash('ada-pass', PASSWORD_BCRYPT),
            'grace_hopper' => 'wcf1:'.sha1('s4lt'.sha1('s4lt'.sha1('grace-pass'))).':s4lt',
            'Linus' => crypt(crypt('linus-pass', '$2a$08$abcdefghijklmnopqrstuv'), '$2a$08$abcdefghijklmnopqrstuv'),
        ];
        $q = fn (string $s) => $this->pdo->quote($s);
        foreach ([
            'CREATE TABLE wcf1_user (userID INTEGER PRIMARY KEY, username TEXT, email TEXT, password TEXT, registrationDate INTEGER, lastActivityTime INTEGER, banned INTEGER, banExpires INTEGER, emailConfirmed TEXT, avatarID INTEGER, avatarPathname TEXT, disableAvatar INTEGER, signature TEXT, disableSignature INTEGER)',
            'CREATE TABLE wcf1_user_group (groupID INTEGER PRIMARY KEY, groupName TEXT, groupType INTEGER, userOnlineMarking TEXT)',
            'CREATE TABLE wcf1_user_to_group (userID INTEGER, groupID INTEGER)',
            'CREATE TABLE wcf1_user_group_option (optionID INTEGER PRIMARY KEY, optionName TEXT)',
            'CREATE TABLE wcf1_user_group_option_value (groupID INTEGER, optionID INTEGER, optionValue TEXT)',
            'CREATE TABLE wcf1_language (languageID INTEGER PRIMARY KEY, isDefault INTEGER)',
            'CREATE TABLE wcf1_language_item (languageID INTEGER, languageItem TEXT, languageItemValue TEXT)',
            'CREATE TABLE wcf1_user_option (optionID INTEGER PRIMARY KEY, optionName TEXT)',
            'CREATE TABLE wcf1_user_option_value (userID INTEGER PRIMARY KEY, userOption2 TEXT, userOption3 TEXT)',
            'CREATE TABLE wcf1_object_type_definition (definitionID INTEGER PRIMARY KEY, definitionName TEXT)',
            'CREATE TABLE wcf1_object_type (objectTypeID INTEGER PRIMARY KEY, definitionID INTEGER, objectType TEXT)',
            'CREATE TABLE wcf1_acl_option (optionID INTEGER PRIMARY KEY, objectTypeID INTEGER, optionName TEXT)',
            'CREATE TABLE wcf1_acl_option_to_group (optionID INTEGER, objectID INTEGER, groupID INTEGER, optionValue INTEGER)',
            'CREATE TABLE wbb1_board (boardID INTEGER PRIMARY KEY, parentID INTEGER, boardType INTEGER, title TEXT, description TEXT, position INTEGER, enableBestAnswer INTEGER)',
            'CREATE TABLE wbb1_thread (threadID INTEGER PRIMARY KEY, boardID INTEGER, topic TEXT, time INTEGER, userID INTEGER, isSticky INTEGER, isAnnouncement INTEGER, isClosed INTEGER, isDeleted INTEGER, isDisabled INTEGER, movedThreadID INTEGER, views INTEGER, bestAnswerPostID INTEGER)',
            'CREATE TABLE wbb1_post (postID INTEGER PRIMARY KEY, threadID INTEGER, userID INTEGER, message TEXT, time INTEGER, isDeleted INTEGER, isDisabled INTEGER, lastEditTime INTEGER)',
            'CREATE TABLE wcf1_file (fileID INTEGER PRIMARY KEY, filename TEXT, fileHash TEXT, fileExtension TEXT)',
            'CREATE TABLE wcf1_attachment (attachmentID INTEGER PRIMARY KEY, objectTypeID INTEGER, objectID INTEGER, userID INTEGER, filename TEXT, fileHash TEXT, fileID INTEGER, showOrder INTEGER)',
            'CREATE TABLE wcf1_reaction_type (reactionTypeID INTEGER PRIMARY KEY, iconFile TEXT, isAssignable INTEGER)',
            'CREATE TABLE wcf1_like (likeID INTEGER PRIMARY KEY, objectID INTEGER, objectTypeID INTEGER, userID INTEGER, time INTEGER, likeValue INTEGER, reactionTypeID INTEGER)',
            'CREATE TABLE wcf1_poll (pollID INTEGER PRIMARY KEY, objectTypeID INTEGER, objectID INTEGER, question TEXT, time INTEGER, endTime INTEGER, isChangeable INTEGER, isPublic INTEGER, maxVotes INTEGER)',
            'CREATE TABLE wcf1_poll_option (optionID INTEGER PRIMARY KEY, pollID INTEGER, optionValue TEXT, votes INTEGER, showOrder INTEGER)',
            'CREATE TABLE wcf1_poll_option_vote (pollID INTEGER, optionID INTEGER, userID INTEGER)',
            'CREATE TABLE wcf1_conversation (conversationID INTEGER PRIMARY KEY, subject TEXT, isDraft INTEGER)',
            'CREATE TABLE wcf1_conversation_message (messageID INTEGER PRIMARY KEY, conversationID INTEGER, userID INTEGER, message TEXT, time INTEGER)',
            'CREATE TABLE wcf1_conversation_to_user (conversationID INTEGER, participantID INTEGER, hideConversation INTEGER, lastVisitTime INTEGER, leftAt INTEGER)',

            "INSERT INTO wcf1_user VALUES
                (1, 'ernestdefoe', 'ernest@wbb.example', ".$q('Bcrypt:'.password_hash('x', PASSWORD_BCRYPT)).", $t0, $t0, 0, 0, NULL, NULL, NULL, 0, NULL, 0),
                (2, 'Ada Lovelace', 'ada@wbb.example', ".$q($pw['Ada Lovelace']).", $t0, $t0, 0, 0, NULL, NULL, '_data/public/files/f5/6e/1-f56e01.png', 0, '<p><em>Analytical engines, mostly.</em></p>', 0),
                (3, 'grace_hopper', 'grace@wbb.example', ".$q($pw['grace_hopper']).", $t0, $t0, 0, 0, NULL, NULL, NULL, 0, NULL, 0),
                (4, 'Linus', 'linus@wbb.example', ".$q($pw['Linus']).", $t0, $t0, 0, 0, NULL, NULL, NULL, 0, NULL, 0),
                (5, 'Marie Curie', 'marie@wbb.example', '', $t0, $t0, 0, 0, NULL, NULL, NULL, 0, NULL, 0),
                (7, 'bannedbob', 'bob@wbb.example', '', $t0, $t0, 1, 0, NULL, NULL, NULL, 0, NULL, 0),
                (8, 'pending_paula', 'paula@wbb.example', '', $t0, $t0, 0, 0, 'abc123', NULL, NULL, 0, NULL, 0)",
            "INSERT INTO wcf1_user_group VALUES (1, 'wcf.acp.group.group1', 1, '%s'), (2, 'wcf.acp.group.group2', 2, '%s'), (3, 'wcf.acp.group.group3', 3, '%s'),
                (4, 'wcf.acp.group.group4', 9, '%s'), (5, 'wcf.acp.group.group5', 4, '%s'), (6, 'Beta Testers', 4, '<span style=\"color: #c0392b\">%s</span>')",
            'INSERT INTO wcf1_user_to_group VALUES (1, 1), (1, 3), (1, 4), (2, 1), (2, 3), (2, 6), (3, 1), (3, 3), (3, 5), (4, 1), (4, 3), (5, 3), (7, 3), (8, 3)',
            "INSERT INTO wcf1_user_group_option VALUES (10, 'admin.general.canUseAcp'), (11, 'mod.general.canUseModeration')",
            "INSERT INTO wcf1_user_group_option_value VALUES (4, 10, '1'), (4, 11, '1'), (5, 11, '1'), (3, 10, '0')",
            'INSERT INTO wcf1_language VALUES (1, 1), (2, 0)',
            "INSERT INTO wcf1_language_item VALUES (1, 'wcf.acp.group.group1', 'Everyone'), (1, 'wcf.acp.group.group2', 'Guests'), (1, 'wcf.acp.group.group3', 'Users'),
                (1, 'wcf.acp.group.group4', 'Administrators'), (1, 'wcf.acp.group.group5', 'Moderators'), (2, 'wcf.acp.group.group5', 'Moderatoren')",
            "INSERT INTO wcf1_user_option VALUES (2, 'birthday'), (3, 'birthdayShowYear')",
            "INSERT INTO wcf1_user_option_value VALUES (1, '0000-00-00', '1'), (2, '1990-12-10', '1'), (4, '1985-05-17', '0')",
            "INSERT INTO wcf1_object_type_definition VALUES (1, 'com.woltlab.wcf.acl'), (2, 'com.woltlab.wcf.like.likeableObject'), (3, 'com.woltlab.wcf.attachment.objectType'), (4, 'com.woltlab.wcf.poll')",
            "INSERT INTO wcf1_object_type VALUES (325, 1, 'com.woltlab.wbb.board'), (328, 2, 'com.woltlab.wbb.likeablePost'), (342, 3, 'com.woltlab.wbb.post'), (349, 4, 'com.woltlab.wbb.post'), (999, 2, 'com.woltlab.wcf.comment')",
            "INSERT INTO wcf1_acl_option VALUES (4, 325, 'canViewBoard'), (5, 325, 'canEnterBoard')",
            'INSERT INTO wcf1_acl_option_to_group VALUES (4, 10, 2, 0), (4, 10, 3, 0), (5, 10, 2, 0), (5, 10, 3, 0), (4, 10, 5, 1)',
            "INSERT INTO wbb1_board VALUES (3, NULL, 1, 'General', '', 1, 0), (4, 3, 0, 'Announcements', '', 1, 0), (5, 3, 0, 'Off-Topic', '', 2, 0), (6, 5, 0, 'Games', '', 1, 0),
                (7, NULL, 1, 'Help', '', 2, 0), (8, 7, 0, 'Questions', 'Ask, and mark the answer that solved it.', 1, 1), (9, 7, 2, 'WoltLab website', '', 2, 0), (10, NULL, 0, 'Staff Room', '', 3, 0),
                (11, NULL, 1, 'Empty category', '', 4, 0)",
            "INSERT INTO wbb1_thread VALUES
                (1, 4, 'Welcome to the test forum', $t0, 1, 1, 0, 0, 0, 0, NULL, 412, NULL),
                (2, 5, 'Formatting showcase', $t0, 3, 0, 0, 0, 0, 0, NULL, 97, NULL),
                (3, 6, 'Screenshot of my build', $t0, 2, 0, 0, 0, 0, 0, NULL, 0, NULL),
                (4, 5, 'Which editor do you use?', $t0, 4, 0, 0, 0, 0, 0, NULL, 0, NULL),
                (5, 8, 'How do I reset my password?', $t0, 5, 0, 0, 0, 0, 0, NULL, 0, 11),
                (6, 4, 'Maintenance on Sunday', $t0, 1, 0, 0, 1, 0, 0, NULL, 0, NULL),
                (7, 10, 'Moderator notes', $t0, 3, 0, 0, 0, 0, 0, NULL, 0, NULL),
                (8, 6, 'Cheap gold!!!', $t0, 7, 0, 0, 0, 1, 0, NULL, 0, NULL),
                (9, 6, 'Which editor do you use?', $t0, 4, 0, 0, 0, 0, 0, 4, 0, NULL)",
            'INSERT INTO wbb1_post VALUES
                (1, 1, 1, '.$q(self::WELCOME).", $t0, 0, 0, 0),
                (2, 1, 2, '<p>Thanks! Glad to be here. ;)</p>', $t0 + 60, 0, 0, 0),
                (3, 2, 3, ".$q(self::SHOWCASE).", $t0 + 120, 0, 0, 0),
                (4, 2, 4, ".$q(self::QUESTION).", $t0 + 180, 0, 0, 0),
                (5, 2, 3, ".$q(self::QUOTE).", $t0 + 240, 0, 0, 0),
                (6, 2, 7, '<p>Spam reply, deleted by a moderator.</p>', $t0 + 250, 1, 0, 0),
                (7, 3, 2, ".$q(self::ATTACHED).", $t0 + 300, 0, 0, 0),
                (8, 4, 4, '<p>Vote below, pick up to two.</p>', $t0 + 360, 0, 0, 0),
                (9, 5, 5, '<p>I forgot it. Help? ¿Qué pasa? 日本語もOK</p>', $t0 + 420, 0, 0, 0),
                (10, 5, 4, '<p>Try turning it off and on again.</p>', $t0 + 480, 0, 0, 0),
                (11, 5, 3, '<p>Use <strong>Forgot password</strong> on the login page.</p>', $t0 + 540, 0, 0, 0),
                (12, 6, 1, '<p>The forum is read-only from 02:00 to 04:00 UTC.</p>', $t0 + 600, 0, 0, 0),
                (13, 7, 3, '<p>Keep an eye on bannedbob.</p>', $t0 + 660, 0, 0, 0),
                (14, 8, 7, '<p>Buy now at spam.example</p>', $t0 + 720, 0, 0, 0),
                (15, 2, 8, '<p>Waiting for approval.</p>', $t0 + 780, 0, 1, 0)",
            "INSERT INTO wcf1_file VALUES (1, 'avatar-2.png', 'f56e01', 'png'), (3, 'my build.png', '157450', 'png'), (4, 'house rules.pdf', 'c896da', 'bin')",
            "INSERT INTO wcf1_attachment VALUES (1, 342, 7, 2, '', '', 3, 0), (2, 342, 7, 2, '', '', 4, 1)",
            "INSERT INTO wcf1_reaction_type VALUES (1, 'like.svg', 1), (2, 'thanks.svg', 1), (3, 'haha.svg', 1), (4, 'confused.svg', 1), (5, 'sad.svg', 1), (6, 'images/reaction/6-party.png', 1)",
            "INSERT INTO wcf1_like VALUES (1, 1, 328, 2, $t0, 1, 1), (2, 1, 328, 4, $t0, 1, 2), (3, 1, 328, 3, $t0, 1, 3), (4, 1, 328, 5, $t0, 1, 1),
                (5, 3, 328, 1, $t0, 1, 4), (6, 7, 328, 4, $t0, 1, 1), (7, 11, 328, 5, $t0, 1, 2), (8, 4, 328, 3, $t0, 1, 5), (9, 4, 328, 2, $t0, 1, 6), (10, 1, 999, 4, $t0, 1, 1)",
            "INSERT INTO wcf1_poll VALUES (1, 349, 8, 'Favourite editor?', $t0, 0, 1, 1, 2)",
            "INSERT INTO wcf1_poll_option VALUES (1, 1, 'Vim', 2, 0), (2, 1, 'Emacs', 1, 1), (3, 1, 'VS Code', 3, 2)",
            'INSERT INTO wcf1_poll_option_vote VALUES (1, 1, 1), (1, 3, 1), (1, 2, 2), (1, 3, 2), (1, 3, 3), (1, 1, 4)',
            "INSERT INTO wcf1_conversation VALUES (1, 'Your account', 0), (2, 'Planning the meetup', 0), (3, 'Unsent draft', 1)",
            "INSERT INTO wcf1_conversation_message VALUES
                (1, 1, 1, '<p>Hi Ada, <strong>welcome</strong>.</p>', $t0),
                (2, 1, 2, '<p>All good, thank you!</p>', $t0 + 600),
                (3, 1, 1, '<p>Great.</p><woltlab-quote data-author=\"Ada Lovelace\" data-link=\"\"><p>All good, thank you!</p></woltlab-quote>', $t0 + 1200),
                (4, 2, 1, '<p>Who is in for the meetup?</p>', $t0),
                (5, 2, 3, '<p>Count me in.</p>', $t0 + 300),
                (6, 2, 4, '<p>Me too.</p>', $t0 + 600),
                (7, 2, 5, '<p>Sorry, I have to leave this one.</p>', $t0 + 900),
                (8, 3, 3, '<p>Never sent.</p>', $t0)",
            "INSERT INTO wcf1_conversation_to_user VALUES (1, 2, 0, $t0 + 700, 0), (1, 1, 0, $t0 + 2000, 0),
                (2, 3, 0, $t0 + 2000, 0), (2, 4, 0, $t0 + 2000, 0), (2, 5, 2, $t0 + 2000, $t0 + 1000), (2, 1, 0, $t0 + 2000, 0)",
        ] as $sql) {
            $this->pdo->exec($sql);
        }
    }

    protected function tearDown(): void
    {
        @unlink($this->source);
        exec('rm -rf '.escapeshellarg($this->dir));

        parent::tearDown();
    }

    /** An import writes each board, member, post and message it brings across: one insert per row is the job, not an N+1. */
    protected function allowedRepeatedQueries(): array
    {
        $shapes = ['tags" where "slug" = ?', 'tags" ("name", "slug"', 'users" where "email" = ?', 'users" ("username"', 'LOWER(username) = ?', 'importer_passwords',
            'discussions" ("title"', 'discussion_tag', 'tags" where "id" = ?', 'posts" ("discussion_id", "number"',
            // Each discussion's counters, once its posts are in (Dst::finalizeDiscussion).
            'COUNT(*) c, MIN(id) first_id', 'select "id", "number", "user_id", "created_at" from', 'set "first_post_id" = ?', 'dialog_messages', 'fof_upload_files', 'importer_files'];

        return [...$shapes, ...array_map(fn ($s) => str_replace('"', '`', $s), $shapes)];
    }

    /** @return array the finished run */
    private function import(): array
    {
        $this->app()->getContainer()->make(\Flarum\Locale\LocaleManager::class)->addTranslations('en', __DIR__.'/../../../resources/locale/en.yml');
        $cfg = ['driver' => 'sqlite', 'database' => $this->source, 'prefix' => 'wcf1_', 'files_path' => $this->dir];
        $response = $this->send($this->request('POST', '/api/importer/start', ['authenticatedAs' => 1, 'json' => ['source' => 'woltlab', 'config' => $cfg]]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $run = json_decode((string) $response->getBody(), true);
        for ($i = 0; $i < 80 && ! $run['done'] && ! $run['failed']; $i++) {
            $run = json_decode((string) $this->send($this->request('POST', '/api/importer/step', ['authenticatedAs' => 1, 'json' => ['runId' => $run['runId']]]))->getBody(), true);
        }
        $this->assertTrue($run['done'], json_encode($run));

        return $run;
    }

    private function uid(string $email): int
    {
        return (int) $this->database()->table('users')->where('email', $email)->value('id');
    }

    #[Test]
    public function a_woltlab_forum_arrives()
    {
        $run = $this->import();
        $db = $this->database();

        // Boards: the link board, the empty category, the deleted thread and the moved stub stay behind.
        $tags = $db->table('tags')->pluck('name')->sort()->values()->all();
        $this->assertSame(['Announcements', 'General', 'Games', 'Help', 'Off-Topic', 'Questions', 'Staff Room'], array_values(array_intersect(['Announcements', 'General', 'Games', 'Help', 'Off-Topic', 'Questions', 'Staff Room'], $tags)));
        $this->assertNotContains('WoltLab website', $tags);
        $this->assertNotContains('Empty category', $tags);
        $this->assertTrue((bool) $db->table('tags')->where('name', 'Staff Room')->value('is_restricted'), 'Closed to guests and members');
        $this->assertFalse((bool) $db->table('tags')->where('name', 'Off-Topic')->value('is_restricted'));
        $this->assertTrue((bool) $db->table('tags')->where('name', 'Questions')->value('is_qna'), 'Best answers on, as on the board');
        // flarum/tags brings a "General" of its own: the board's is the one Off-Topic is under.
        $general = (int) $db->table('tags')->where('name', 'Off-Topic')->value('parent_id');
        $this->assertSame('General', $db->table('tags')->where('id', $general)->value('name'));
        $this->assertSame($general, (int) $db->table('tags')->where('name', 'Games')->value('parent_id'), 'Games, under Off-Topic under General, files under General');
        $this->assertSame(1, $db->table('discussions')->where('title', 'Which editor do you use?')->count(), 'The moved thread\'s stub is not a second discussion');
        $this->assertSame(0, $db->table('discussions')->where('title', 'Cheap gold!!!')->count());

        $welcome = $db->table('discussions')->where('title', 'Welcome to the test forum')->first();
        $this->assertTrue((bool) $welcome->is_sticky);
        $this->assertSame(412, (int) $welcome->view_count);
        $this->assertTrue((bool) $db->table('discussions')->where('title', 'Maintenance on Sunday')->value('is_locked'));

        // Members: a ban for good, an address never confirmed, display names kept.
        $this->assertNotNull($db->table('users')->where('email', 'bob@wbb.example')->value('suspended_until'));
        $this->assertFalse((bool) $db->table('users')->where('email', 'paula@wbb.example')->value('is_email_confirmed'));
        $this->assertTrue((bool) $db->table('users')->where('email', 'ada@wbb.example')->value('is_email_confirmed'));

        // Groups: Administrators → Admin, Moderators → Mod, Beta Testers created with its colour; Everyone is nobody's group here.
        $ada = $this->uid('ada@wbb.example');
        $grace = $this->uid('grace@wbb.example');
        $this->assertTrue($db->table('group_user')->where('user_id', $this->uid('ernest@wbb.example'))->where('group_id', 1)->exists());
        $this->assertTrue($db->table('group_user')->where('user_id', $grace)->where('group_id', 4)->exists());
        $beta = $db->table('groups')->where('name_singular', 'Beta Testers')->first();
        $this->assertNotNull($beta, json_encode($run['summary'] ?? $run));
        $this->assertSame('#c0392b', $beta->color);
        $this->assertTrue($db->table('group_user')->where('user_id', $ada)->where('group_id', $beta->id)->exists());
        $this->assertFalse($db->table('groups')->where('name_singular', 'Everyone')->exists());

        // Profiles: Ada's picture and birthday; Linus hid his year.
        $users = $db->table('users')->whereIn('id', [$ada, $this->uid('linus@wbb.example')])->get(['id', 'avatar_url', 'birthday', 'show_age', 'signature'])->keyBy('id');
        $this->assertNotEmpty($users[$ada]->avatar_url);
        $this->assertSame('1990-12-10', substr((string) $users[$ada]->birthday, 0, 10));
        $this->assertSame('1904-05-17', substr((string) $users[$this->uid('linus@wbb.example')]->birthday, 0, 10), 'The year Linus hid stays hidden');
        $this->assertStringContainsString('Analytical engines', (string) $users[$ada]->signature);

        // Posts: formatting, a quote that names its post, a mention, spoiler, code, embeds and email.
        $showcase = (int) $db->table('discussions')->where('title', 'Formatting showcase')->value('id');
        $posts = $db->table('posts')->where('discussion_id', $showcase)->orderBy('number')->pluck('content')->all();
        $this->assertCount(3, $posts, 'The deleted and the unapproved reply stay behind');
        $this->assertStringContainsString('<SPOILER', $posts[0].implode('', $posts));
        $this->assertStringContainsString('Hello, &lt;world&gt; &amp; friends', $posts[0]);
        $this->assertStringContainsString('<EMAIL email="linus@example.org">', $posts[1]);
        $linusPost = (int) $db->table('posts')->where('discussion_id', $showcase)->where('number', 2)->value('id');
        $this->assertStringContainsString('<POSTMENTION', $posts[2], 'The quote of post 4 points at that post here: '.$posts[2]);
        $this->assertStringContainsString('id="'.$linusPost.'"', $posts[2]);
        $this->assertStringContainsString('<USERMENTION', $posts[2]);
        $this->assertStringContainsString('<DEL>', (string) $db->table('posts')->where('discussion_id', $welcome->id)->where('number', 1)->value('content'));

        // Attachments: the image shown in the post, the PDF a link, both copied.
        $attached = (string) $db->table('posts')->where('discussion_id', $db->table('discussions')->where('title', 'Screenshot of my build')->value('id'))->value('content');
        $this->assertStringContainsString('<IMG', $attached);
        $this->assertStringContainsString('house rules.pdf', $attached);
        $this->assertSame(2, $db->table('fof_upload_files')->count());

        // Best answer: grace's answer, marked by the asker.
        $question = $db->table('discussions')->where('title', 'How do I reset my password?')->first();
        $this->assertSame((int) $db->table('posts')->where('discussion_id', $question->id)->where('number', 3)->value('id'), (int) $question->best_answer_post_id);
        $this->assertSame($this->uid('marie@wbb.example'), (int) $question->best_answer_user_id);

        // Poll: two choices each, public, changeable; every vote kept.
        $poll = $db->table('polls')->first();
        $this->assertSame('Favourite editor?', $poll->question);
        $this->assertSame(6, $db->table('poll_votes')->count());

        // Reactions: five WoltLab emoji; the custom picture counted, the comment's like not a post's.
        $kinds = $db->table('post_reactions')->join('reactions', 'reactions.id', '=', 'post_reactions.reaction_id')->pluck('reactions.identifier')->sort()->values()->all();
        $this->assertCount(8, $kinds, json_encode($run['summary'] ?? []));
        $this->assertContains('thumbsup', $kinds);
        $this->assertSame(3, $db->table('post_likes')->count(), 'The likes are likes in Likes too');

        // Conversations: a direct one, and a group without Marie, who left; the draft stays behind.
        $direct = $db->table('dialogs')->where('type', 'direct')->first();
        $this->assertNotNull($direct);
        $this->assertSame(3, $db->table('dialog_messages')->where('dialog_id', $direct->id)->count());
        $group = $db->table('dialogs')->where('type', 'group')->first();
        $this->assertNotNull($group, 'Four people make a group conversation');
        $this->assertSame(4, $db->table('dialog_messages')->where('dialog_id', $group->id)->count());
        $this->assertFalse($db->table('dialog_user')->where('dialog_id', $group->id)->where('user_id', $this->uid('marie@wbb.example'))->exists(), 'Marie left');
        $this->assertSame(7, $db->table('dialog_messages')->count(), 'The unsent draft stays behind');
    }

    #[Test]
    public function old_woltlab_passwords_sign_in()
    {
        $this->import();
        $login = fn (string $who, string $pw) => $this->send($this->request('POST', '/api/token', ['json' => ['identification' => $who, 'password' => $pw]]))->getStatusCode();

        $this->assertSame(200, $login('ada@wbb.example', 'ada-pass'), 'WoltLab\'s bcrypt is copied');
        $this->assertSame(401, $login('grace@wbb.example', 'wrong'));
        $this->assertSame(200, $login('grace@wbb.example', 'grace-pass'), 'WCF 1');
        $this->assertSame(200, $login('linus@wbb.example', 'linus-pass'), 'A bare double bcrypt from before Suite 5.4');
    }

    #[Test]
    public function woltlab_markup_and_older_bbcode_bodies_become_html()
    {
        $clean = fn (string $body) => \ErnestDefoe\Importer\Markup\Html::clean(WoltlabImporter::html($body));

        // What WoltLab's editor stores for size and colour (sizes in points).
        $this->assertSame('<p><span data-size="24">Big text</span> and <span data-color="#e74c3c">red text</span>.</p>',
            $clean('<p><span style="font-size: 18pt;">Big text</span> and <span style="color:#e74c3c;">red text</span>.</p>'));
        // The BBCodes it keeps as BBCodes.
        $this->assertSame('<p><span data-size="24">Big</span> <span data-color="#e74c3c">red</span> <del>gone</del></p>',
            $clean('<p><woltlab-metacode data-name="size" data-attributes="WzE4XQ==">Big</woltlab-metacode> <woltlab-metacode data-name="color" data-attributes="WyIjZTc0YzNjIl0=">red</woltlab-metacode> <woltlab-metacode data-name="s">gone</woltlab-metacode></p>'));
        // A body with no markup at all: an older board's BBCode.
        $this->assertStringContainsString('<strong>bold</strong>', $clean('Some [b]bold[/b] text'));
    }

    #[Test]
    public function every_password_format_woltlab_stores_is_understood()
    {
        $bcrypt = password_hash('x', PASSWORD_BCRYPT);
        $this->assertSame([$bcrypt, null], WoltlabImporter::password('Bcrypt:'.$bcrypt));
        $this->assertSame('wcf2', WoltlabImporter::password('DoubleBcrypt:'.$bcrypt)[1]['scheme']);
        $this->assertSame(['scheme' => 'wcf1', 'hash' => 'abc', 'salt' => 's'], WoltlabImporter::password('wcf1:abc:s')[1]);
        $this->assertSame(['scheme' => 'vb', 'hash' => 'abc', 'salt' => 's'], WoltlabImporter::password('Vb4:abc:s')[1]);
        $this->assertSame('mybb', WoltlabImporter::password('Ipb3:abc:s')[1]['scheme']);
        $this->assertSame('phpass', WoltlabImporter::password('phpass:$H$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0:')[1]['scheme']);
        $this->assertSame('unknown', WoltlabImporter::password('Joomla3:abc')[1]['scheme']);
        $this->assertSame([null, null], WoltlabImporter::password(''));
    }
}
