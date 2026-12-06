<?php

namespace ErnestDefoe\Importer\Importers;

use ErnestDefoe\Importer\Markup\Html;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * WoltLab Suite (Burning Board 5 / 6, WoltLab Suite 3.0 and later) → Flarum.
 *   wbb1_board (boards, and a category that holds one) → tags · wcf1_user → users
 *   wbb1_thread → discussions · wbb1_post → posts · wcf1_conversation* → messages
 *
 * One install number names both families of tables: `wcf<N>_` for the core
 * and `wbb<N>_` for the forum. The wizard's table prefix is `wcf1_` (or just
 * the number), and the forum's tables follow from it.
 *
 * Posts are HTML with WoltLab's own elements for quotes, spoilers, mentions,
 * attachments and the BBCodes it keeps as BBCodes ({@see html()}). Passwords
 * are `<algorithm>:<hash>` ({@see password()}): WoltLab's bcrypt is copied
 * as it is, and the older ones are checked at the member's first sign-in.
 */
class WoltlabImporter
{
    /** wcf<N>_ and wbb<N>_ from the wizard's prefix: "wcf1_", "wbb1_" or "1". */
    private static function prefixes(array $cfg): array
    {
        $n = preg_match('/(\d+)/', (string) ($cfg['prefix'] ?? ''), $m) ? $m[1] : '1';

        return ['wcf'.$n.'_', 'wbb'.$n.'_'];
    }

    /**
     * A WoltLab password → [bcrypt hash to copy, or a legacy password to check
     * at first sign-in]. WoltLab stores `<algorithm>:<hash>`; before Suite 5.4
     * a bare `$2a$` hash was its double bcrypt. Boards WoltLab imported keep
     * the other board's hash under that board's name.
     *
     * @return array{0:?string,1:?array}
     */
    public static function password(string $stored): array
    {
        if ($stored === '') {
            return [null, null];
        }
        if (preg_match('#^\$2[afxy]\$#', $stored)) {
            return [null, ['scheme' => 'wcf2', 'hash' => $stored, 'salt' => null]];
        }
        [$algo, $hash] = array_pad(explode(':', $stored, 2), 2, '');
        // The salted ones keep "hash:salt".
        [$h, $salt] = array_pad(explode(':', $hash, 2), 2, '');
        $as = fn (string $scheme, bool $salted = true) => [null, ['scheme' => $scheme, 'hash' => $salted ? $h : $hash, 'salt' => $salted ? $salt : null]];

        return match (strtolower($algo)) {
            'bcrypt', 'xf12' => preg_match('#^\$2[aby]\$#', $hash) ? [$hash, null] : [null, null],
            'argon2', 'cryptmd5' => [null, ['scheme' => 'native', 'hash' => $h, 'salt' => null]],
            'doublebcrypt', 'wcf2' => $as('wcf2', false),
            'wcf1' => $as('wcf1'),
            'wbb2' => $as('wbb2', false),
            'vb3', 'vb4', 'vb5', 'ipb2' => $as('vb'),
            'vb5bcrypt', 'vb5argon2' => $as('vb5', false),
            'mybb1', 'ipb3' => $as('mybb'),
            'smf1', 'smf2' => $as('smf'),
            'xf1' => $as('xf1'),
            'phpbb3' => [null, Src::legacy($hash) ?? ['scheme' => 'native', 'hash' => $hash, 'salt' => null]],
            'phpass' => [null, ['scheme' => 'phpass', 'hash' => $h, 'salt' => null]],
            default => [null, ['scheme' => 'unknown', 'hash' => $hash, 'salt' => null]],
        };
    }

    public static function test(array $cfg): array
    {
        [$c, $b] = self::prefixes($cfg);
        $conn = Src::connect($cfg);
        $sb = $conn->getSchemaBuilder();
        foreach ([$c.'user', $b.'board', $b.'thread', $b.'post'] as $req) {
            if (! $sb->hasTable($req)) {
                throw new \RuntimeException(Src::t('not_source.woltlab', ['table' => $req]));
            }
        }

        return ['ok' => true, 'counts' => [
            'users' => (int) $conn->table($c.'user')->count(),
            'categories' => (int) $conn->table($b.'board')->where('boardType', '<>', 2)->count(),
            'topics' => (int) self::threads($conn, $b)->count(),
            'posts' => (int) $conn->table($b.'post')->count(),
        ]];
    }

    /** @return Phase[] */
    public static function phases(array $cfg): array
    {
        [$c, $b] = self::prefixes($cfg);
        $hasTags = Dst::hasTags();

        return array_merge([
            new Phase(
                'tags',
                'categories',
                fn () => $hasTags ? (int) Src::connect($cfg)->table($b.'board')->where('boardType', '<>', 2)->count() : 0,
                function ($cursor, $limit, Ctx $ctx) use ($hasTags, $c, $b) {
                    if (! $hasTags) {
                        return ['cursor' => null, 'processed' => 0, 'done' => true, 'summary' => []];
                    }
                    $conn = $ctx->src();
                    /*
                     * The whole board tree, once per batch (a forum has a few
                     * dozen boards). Flarum nests one level, so a board is filed
                     * under the root-most category or board above it, and a
                     * category is a tag only when it holds a board. A link
                     * (boardType 2) is no place to post: it is left out.
                     */
                    $boards = $conn->table($b.'board')->get()->keyBy('boardID');
                    $root = function (int $id) use ($boards) {
                        $top = null;
                        for ($seen = []; ($n = $boards->get($id)) && ! isset($seen[$id]); $id = (int) $n->parentID) {
                            $seen[$id] = true;
                            $top = (int) $n->boardType !== 2 ? $n : $top;
                        }

                        return $top;
                    };
                    $tops = [];
                    foreach ($boards as $n) {
                        if ((int) $n->boardType === 0 && ($t = $root((int) $n->boardID))) {
                            $tops[$t->boardID] = true;
                        }
                    }
                    $denied = self::boardDenied($conn, $c, $boards);
                    $bestAnswer = Dst::bestAnswerEnabled() && Dst::hasColumn('tags', 'is_qna');
                    $make = function ($n, ?int $parent) use ($denied, $bestAnswer) {
                        $id = Dst::tag(trim((string) $n->title) ?: 'Board', Src::tagSlug(trim((string) $n->title) ?: 'board', (int) $n->boardID), trim(strip_tags((string) ($n->description ?? ''))) ?: null, null, (int) ($n->position ?? 0), $parent, $denied((int) $n->boardID));
                        // Burning Board's "best answer" switch, per board → FoF Best Answer's, per tag.
                        if ($bestAnswer && ! empty($n->enableBestAnswer)) {
                            Dst::db()->table('tags')->where('id', $id)->update(['is_qna' => true]);
                        }

                        return $id;
                    };

                    $rows = $boards->filter(fn ($n) => (int) $n->boardType !== 2 && (int) $n->boardID > (int) $cursor)->sortBy('boardID')->take($limit)->values();
                    $parents = [];
                    foreach ($rows as $n) {
                        if (($t = $root((int) $n->boardID)) && (int) $t->boardID !== (int) $n->boardID) {
                            $parents[$n->boardID] = $t;
                        }
                    }
                    $known = $ctx->mapGet('tag', array_map(fn ($t) => $t->boardID, $parents));
                    $map = $made = [];
                    $count = 0;
                    foreach ($rows as $n) {
                        $cursor = $n->boardID;
                        if ((int) $n->boardType === 1 && ! isset($tops[$n->boardID])) {
                            continue; // an empty category, or one nested inside another
                        }
                        $parent = null;
                        if ($t = $parents[$n->boardID] ?? null) {
                            $parent = $map[$t->boardID] ?? $known[(string) $t->boardID] ?? ($made[$t->boardID] ??= $make($t, null));
                        }
                        $map[$n->boardID] = $make($n, $parent);
                        $count++;
                    }
                    $ctx->mapPut('tag', $map);

                    return ['cursor' => (int) $cursor, 'processed' => count($rows), 'done' => count($rows) < $limit, 'summary' => ['categories' => $count]];
                }
            ),

            new Phase(
                'users',
                'members',
                fn () => (int) Src::connect($cfg)->table($c.'user')->count(),
                function ($cursor, $limit, Ctx $ctx) use ($c) {
                    $conn = $ctx->src();
                    $rows = $conn->table($c.'user')->where('userID', '>', (int) $cursor)->orderBy('userID')->limit($limit)->get();
                    $map = [];
                    $n = $skip = 0;
                    foreach ($rows as $u) {
                        $cursor = $u->userID;
                        $email = trim((string) ($u->email ?? ''));
                        if ($email === '') {
                            $skip++;

                            continue;
                        }
                        [$hash, $legacy] = self::password((string) ($u->password ?? ''));
                        // A ban with banExpires 0 is for good.
                        $until = ! empty($u->banned) ? ((int) ($u->banExpires ?? 0) > 0 ? Carbon::createFromTimestamp((int) $u->banExpires) : Carbon::create(2038, 1, 1)) : null;
                        // Suite 5.4+: emailConfirmed holds the code until the address is confirmed. Before: activationCode.
                        $confirmed = property_exists($u, 'emailConfirmed') ? $u->emailConfirmed === null : (int) ($u->activationCode ?? 0) === 0;
                        $last = (int) ($u->lastActivityTime ?? 0) > 0 ? Carbon::createFromTimestamp((int) $u->lastActivityTime) : null;

                        try {
                            $map[$u->userID] = Dst::user(Src::username($u->username ?? null, (int) $u->userID), $email, $hash, Src::ts($u->registrationDate ?? null), $last, $legacy, $confirmed, $until, display: $u->username ?? null);
                            $n++;
                        } catch (\Throwable) {
                            $skip++;
                        }
                    }
                    $ctx->mapPut('user', $map);

                    return ['cursor' => (int) $cursor, 'processed' => count($rows), 'done' => count($rows) < $limit, 'summary' => ['users' => $n, 'skipped' => $skip]];
                }
            ),

            new Phase(
                'topics',
                'topics',
                fn () => (int) self::threads(Src::connect($cfg), $b)->count(),
                function ($cursor, $limit, Ctx $ctx) use ($hasTags, $b) {
                    $rows = self::threads($ctx->src(), $b)->where('threadID', '>', (int) $cursor)->orderBy('threadID')->limit($limit)->get();
                    $userMap = $ctx->mapGet('user', $rows->pluck('userID')->filter()->all());
                    $tagMap = $hasTags ? $ctx->mapGet('tag', $rows->pluck('boardID')->all()) : [];
                    $known = $ctx->known('topic', $rows->pluck('threadID'));
                    $map = [];
                    $n = 0;
                    foreach ($rows as $t) {
                        $cursor = $t->threadID;
                        if (isset($known[(string) $t->threadID])) {
                            continue;
                        }
                        $did = Dst::discussion(trim((string) $t->topic) ?: 'Untitled', $userMap[(string) $t->userID] ?? null, Src::ts($t->time ?? null),
                            ! empty($t->isSticky) || ! empty($t->isAnnouncement), ! empty($t->isClosed), viewCount: (int) ($t->views ?? 0));
                        $map[$t->threadID] = $did;
                        if ($hasTags && isset($tagMap[(string) $t->boardID])) {
                            Dst::attachTag($did, $tagMap[(string) $t->boardID]);
                        }
                        $n++;
                    }
                    $ctx->mapPut('topic', $map);

                    return ['cursor' => (int) $cursor, 'processed' => count($rows), 'done' => count($rows) < $limit, 'summary' => ['topics' => $n]];
                }
            ),

            ...Phases::posts(
                $b.'post',
                'threadID',
                'postID',
                fn () => (int) Src::connect($cfg)->table($b.'post')->count(),
                fn ($post, ?Attachments $files = null) => [
                    'tid' => (int) $post->threadID, 'pid' => (int) $post->postID, 'uid' => $post->userID,
                    'html' => self::html($post->message ?? '', $files?->resolver($post->postID)), 'at' => Src::ts($post->time ?? null),
                    'ok' => empty($post->isDeleted) && empty($post->isDisabled),
                ],
                null,
                'lastEditTime',
                self::attachments($cfg),
            ),

            // Burning Board's best answers → FoF Best Answer, once the posts are here.
            new Phase(
                'best-answers',
                'posts',
                fn () => 0,
                function ($cursor, $limit, Ctx $ctx) use ($b) {
                    $conn = $ctx->src();
                    if (! Dst::bestAnswerEnabled() || ! $conn->getSchemaBuilder()->hasColumn($b.'thread', 'bestAnswerPostID')) {
                        return ['cursor' => null, 'processed' => 0, 'done' => true, 'summary' => []];
                    }
                    $rows = $conn->table($b.'thread as t')->join($b.'post as p', 'p.postID', '=', 't.bestAnswerPostID')
                        ->where('t.threadID', '>', (int) $cursor)->where('t.bestAnswerPostID', '>', 0)->orderBy('t.threadID')->limit($limit)
                        ->get(['t.threadID', 't.userID as asker', 'p.postID', 'p.userID as author', 'p.time']);
                    $maps = $ctx->mapMany(['topic' => $rows->pluck('threadID')->all(), 'post' => $rows->pluck('postID')->all(), 'user' => [...$rows->pluck('asker')->all(), ...$rows->pluck('author')->all()]]);
                    $accepted = [];
                    foreach ($rows as $r) {
                        $cursor = $r->threadID;
                        $did = $maps['topic'][(string) $r->threadID] ?? null;
                        $pid = $maps['post'][(string) $r->postID] ?? null;
                        // Burning Board does not say who marked it, or when: the asker, at the answer's time.
                        if ($did && $pid && ! Dst::db()->table('discussions')->where('id', $did)->value('best_answer_post_id')) {
                            $accepted[$did] = [(int) $pid, $maps['user'][(string) $r->asker] ?? null, Src::ts($r->time), $maps['user'][(string) $r->author] ?? null];
                        }
                    }
                    Dst::bestAnswers($accepted);

                    return ['cursor' => (int) $cursor, 'processed' => count($rows), 'done' => count($rows) < $limit, 'summary' => array_filter(['best_answers' => count($accepted)])];
                }
            ),

        ], Phases::tail());
    }

    /**
     * Reactions (likes and dislikes before Suite 5.2) on posts → FoF Reactions,
     * and the likes among them → Likes as well.
     */
    public static function reactions(array $cfg): array
    {
        [$c] = self::prefixes($cfg);
        $likes = function ($conn) use ($c) {
            $type = $conn->getSchemaBuilder()->hasTable($c.'like') ? self::objectType($conn, $c, 'com.woltlab.wcf.like.likeableObject', 'com.woltlab.wbb.likeablePost') : null;

            return $type === null ? null : $conn->table($c.'like')->where('objectTypeID', $type);
        };

        return ['woltlab' => [
            'count' => fn () => ($q = $likes(Src::connect($cfg))) ? (int) $q->count() : 0,
            'types' => fn (ConnectionInterface $conn) => self::reactionTypes($conn, $c),
            'likes' => true,
            'fetch' => function (int $after, int $limit, Ctx $ctx) use ($likes, $c) {
                $conn = $ctx->src();
                if (! $q = $likes($conn)) {
                    return ['cursor' => $after, 'rows' => 0, 'done' => true, 'reactions' => []];
                }
                $reactions = $conn->getSchemaBuilder()->hasColumn($c.'like', 'reactionTypeID');
                $rows = $q->where('likeID', '>', $after)->orderBy('likeID')->limit($limit)->get();
                $out = [];
                foreach ($rows as $l) {
                    $after = (int) $l->likeID;
                    $key = $reactions && (int) ($l->reactionTypeID ?? 0) > 0 ? (string) $l->reactionTypeID : ((int) $l->likeValue < 0 ? 'dislike' : 'like');
                    $out[] = [(string) $l->objectID, $l->userID, $key, (int) ($l->time ?? 0) > 0 ? Carbon::createFromTimestamp((int) $l->time) : null];
                }

                return ['cursor' => $after, 'rows' => count($rows), 'done' => count($rows) < $limit, 'reactions' => $out];
            },
        ]];
    }

    /** A moved thread leaves a row behind that points at the real one; deleted and unapproved threads stay behind. */
    private static function threads(ConnectionInterface $conn, string $b): Builder
    {
        return $conn->table($b.'thread')->whereNull('movedThreadID')->where('isDeleted', 0)->where('isDisabled', 0);
    }

    /** An object type's id on this board, by its definition and name: the ids differ from one install to the next. */
    private static function objectType(ConnectionInterface $conn, string $c, string $definition, string $name): ?int
    {
        static $cache = [];
        $key = spl_object_id($conn).'|'.$definition.'|'.$name;
        if (! array_key_exists($key, $cache)) {
            $id = $conn->table($c.'object_type as o')->join($c.'object_type_definition as d', 'd.definitionID', '=', 'o.definitionID')
                ->where('d.definitionName', $definition)->where('o.objectType', $name)->value('o.objectTypeID');
            $cache[$key] = $id !== null ? (int) $id : null;
        }

        return $cache[$key];
    }

    /** WoltLab's own reaction pictures, by file name, and the emoji each one shows. */
    private const REACTION_EMOJI = ['like' => '1f44d', 'thanks' => '2764', 'haha' => '1f602', 'confused' => '1f615', 'sad' => '1f622', 'dislike' => '1f44e'];

    /**
     * The board's reaction kinds (Suite 5.2+), by id: the five WoltLab ships
     * are emoji, and one an admin made from a picture of their own is not.
     * Likes and dislikes from before reactions are 'like' and 'dislike'.
     *
     * @return array<string, array{code:?string, enabled:bool}>
     */
    private static function reactionTypes(ConnectionInterface $conn, string $c): array
    {
        $types = ['like' => ['code' => '1f44d', 'enabled' => true], 'dislike' => ['code' => '1f44e', 'enabled' => true]];
        if ($conn->getSchemaBuilder()->hasTable($c.'reaction_type')) {
            foreach ($conn->table($c.'reaction_type')->get() as $t) {
                $file = strtolower(pathinfo((string) $t->iconFile, PATHINFO_FILENAME));
                $types[(string) $t->reactionTypeID] = ['code' => self::REACTION_EMOJI[$file] ?? null, 'enabled' => (bool) ($t->isAssignable ?? true)];
            }
        }

        return $types;
    }

    /**
     * Whether a board was closed to guests AND registered members: a staff
     * board. Permissions are per group in wcf<N>_acl_option_to_group, and a
     * board without its own setting has its parent's, as Burning Board reads
     * them; the nearest board that says anything decides.
     *
     * @return \Closure(int):bool
     */
    private static function boardDenied(ConnectionInterface $conn, string $c, \Illuminate\Support\Collection $boards): \Closure
    {
        $type = $conn->getSchemaBuilder()->hasTable($c.'acl_option_to_group') ? self::objectType($conn, $c, 'com.woltlab.wcf.acl', 'com.woltlab.wbb.board') : null;
        if ($type === null) {
            return fn () => false;
        }
        $groups = $conn->table($c.'user_group')->whereIn('groupType', [2, 3])->pluck('groupID', 'groupType')->all();
        $entries = [];
        foreach ($conn->table($c.'acl_option_to_group as g')->join($c.'acl_option as o', 'o.optionID', '=', 'g.optionID')
            ->where('o.objectTypeID', $type)->whereIn('o.optionName', ['canViewBoard', 'canEnterBoard'])->whereIn('g.groupID', array_values($groups))
            ->get(['g.objectID', 'g.groupID', 'g.optionValue']) as $e) {
            $entries[(int) $e->objectID][(int) $e->groupID][] = (int) $e->optionValue;
        }
        $blocked = function (int $id, int $group) use ($boards, $entries): bool {
            for ($seen = []; ($n = $boards->get($id)) && ! isset($seen[$id]); $id = (int) $n->parentID) {
                $seen[$id] = true;
                if (isset($entries[$id][$group])) {
                    return in_array(0, $entries[$id][$group], true);
                }
            }

            return false;
        };

        return fn (int $id) => $entries && isset($groups[2], $groups[3]) && $blocked($id, (int) $groups[2]) && $blocked($id, (int) $groups[3]);
    }

    /**
     * WoltLab's stored HTML → HTML {@see Html::clean()} reads. Suite 3.0+
     * keeps a post as HTML with elements of its own:
     *
     *   <woltlab-quote data-author data-link>   a quote; the link names the post
     *   <woltlab-spoiler data-label>             a spoiler
     *   <woltlab-metacode data-name data-attributes="base64 JSON array">
     *       the BBCodes it keeps as BBCodes: user (a mention), attach, s, sub,
     *       sup, color, size, font, align, email, media, url, …
     *   <pre data-highlighter data-file>        code, and its language
     *   <kbd>                                    inline code ([tt])
     *
     * A body with no markup at all is an older board's BBCode.
     */
    public static function html(?string $html, ?\Closure $attachment = null): string
    {
        $html = trim((string) $html);
        if ($html === '') {
            return '';
        }
        if (! str_contains($html, '<')) {
            return Bbcode::toHtml($html, array_filter(['attachment' => $attachment]));
        }
        $root = Html::load($html);
        if (! $root) {
            return '';
        }
        $doc = $root->ownerDocument;
        // Innermost first, so a quote inside a quote is rewritten before its parent moves.
        $els = [];
        foreach (['woltlab-quote', 'woltlab-spoiler', 'woltlab-metacode', 'pre', 'kbd'] as $tag) {
            foreach ($root->getElementsByTagName($tag) as $el) {
                $els[] = $el;
            }
        }
        usort($els, fn ($a, $b) => self::depth($b) <=> self::depth($a));
        foreach ($els as $el) {
            $new = self::element($el, $doc, $attachment);
            if ($new !== $el) {
                if ($new) {
                    // An element that wrote its own contents (a mention, a link's address) keeps them.
                    if (! $new->hasChildNodes() && $new->nodeName !== 'img') {
                        while ($el->firstChild) {
                            $new->appendChild($el->firstChild);
                        }
                    }
                    $el->parentNode->replaceChild($new, $el);
                } else {
                    while ($el->firstChild) {
                        $el->parentNode->insertBefore($el->firstChild, $el);
                    }
                    $el->parentNode->removeChild($el);
                }
            }
        }
        // WoltLab writes an empty line as <p><br></p>, and a line after a block as
        // <p><br>text: a paragraph break already says so.
        foreach (iterator_to_array($root->getElementsByTagName('p')) as $p) {
            while (($first = $p->firstChild) instanceof \DOMElement && $first->nodeName === 'br') {
                $p->removeChild($first);
            }
            if (trim($p->textContent) === '' && ! $p->firstChild) {
                $p->parentNode->removeChild($p);
            }
        }

        return Html::save($root);
    }

    private static function depth(\DOMNode $n): int
    {
        for ($d = 0; $n = $n->parentNode; $d++);

        return $d;
    }

    /** One WoltLab element → its canonical one (children moved over by the caller), the same element, or null to unwrap it. */
    private static function element(\DOMElement $el, \DOMDocument $doc, ?\Closure $attachment): \DOMElement|null
    {
        $tag = strtolower($el->nodeName);
        if ($tag === 'pre') {
            if (($lang = $el->getAttribute('data-highlighter')) !== '' && $el->getAttribute('data-lang') === '') {
                $el->setAttribute('data-lang', $lang);
            }

            return $el;
        }
        if ($tag === 'kbd') {
            return $doc->createElement('code');
        }
        if ($tag === 'woltlab-quote') {
            $q = $doc->createElement('blockquote');
            if (($who = trim($el->getAttribute('data-author'))) !== '') {
                $q->setAttribute('data-cite', $who);
            }
            if (preg_match('/(?:[?&]postID=|#post)(\d+)/', html_entity_decode($el->getAttribute('data-link')), $m)) {
                $q->setAttribute('data-post', $m[1]);
            }

            return $q;
        }
        if ($tag === 'woltlab-spoiler') {
            $d = $doc->createElement('details');
            if (($label = trim($el->getAttribute('data-label'))) !== '') {
                $d->setAttribute('data-title', $label);
            }

            return $d;
        }
        // <woltlab-metacode>
        $args = json_decode((string) base64_decode($el->getAttribute('data-attributes'), true), true);
        $args = is_array($args) ? array_values($args) : [];
        $arg = fn (int $i) => is_scalar($args[$i] ?? null) ? trim((string) $args[$i]) : '';
        $styled = function (string $tag, string $style) use ($doc) {
            $e = $doc->createElement($tag);
            $e->setAttribute('style', $style);

            return $e;
        };

        switch (strtolower($el->getAttribute('data-name'))) {
            case 'user':
                $span = $doc->createElement('span');
                $name = trim($el->textContent);
                $span->setAttribute('data-mention', $name);
                $span->setAttribute('data-user-name', $name);
                if (ctype_digit($arg(0))) {
                    $span->setAttribute('data-user', $arg(0));
                }
                while ($el->firstChild) {
                    $el->removeChild($el->firstChild);
                }
                $span->appendChild($doc->createTextNode('@'.$name));

                return $span;
            case 'attach':
                $att = $attachment && $arg(0) !== '' ? $attachment($arg(0)) : null;
                if (! $att) {
                    return null;
                }
                if ($att['isImage']) {
                    $img = $doc->createElement('img');
                    $img->setAttribute('src', $att['url']);
                    $img->setAttribute('alt', $att['filename']);

                    return $img;
                }
                $a = $doc->createElement('a');
                $a->setAttribute('href', $att['url']);
                $a->appendChild($doc->createTextNode($att['filename']));

                return $a;
            case 's':
                return $doc->createElement('del');
            case 'sub':
            case 'sup':
                return $doc->createElement(strtolower($el->getAttribute('data-name')));
            case 'color':
                return Html::color($arg(0)) ? $styled('span', 'color: '.$arg(0)) : null;
            case 'size':
                // WoltLab's sizes are points.
                return (int) $arg(0) > 0 ? $styled('span', 'font-size: '.(int) round((int) $arg(0) * 4 / 3).'px') : null;
            case 'align':
            case 'center':
            case 'left':
            case 'right':
            case 'justify':
                $where = strtolower($el->getAttribute('data-name')) === 'align' ? $arg(0) : strtolower($el->getAttribute('data-name'));

                return in_array($where, ['center', 'right', 'justify'], true) ? $styled('div', 'text-align: '.$where) : null;
            case 'email':
                $mail = $arg(0) !== '' ? $arg(0) : trim($el->textContent);
                if (! filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                    return null;
                }
                $a = $doc->createElement('a');
                $a->setAttribute('href', 'mailto:'.$mail);
                if (trim($el->textContent) === '') {
                    $a->appendChild($doc->createTextNode($mail));
                }

                return $a;
            case 'url':
                $href = $arg(0) !== '' ? $arg(0) : trim($el->textContent);
                if (! Html::safeUrl($href)) {
                    return null;
                }
                $a = $doc->createElement('a');
                $a->setAttribute('href', $href);
                if (trim($el->textContent) === '') {
                    $a->appendChild($doc->createTextNode($href));
                }

                return $a;
            case 'media':
                $f = $doc->createElement('figure');
                $f->setAttribute('data-media', trim($el->textContent));
                while ($el->firstChild) {
                    $el->removeChild($el->firstChild);
                }

                return $f;
            case 'tt':
            case 'icode':
                return $doc->createElement('code');
            default:
                return null; // font, wsm, wsa and the rest: their text stays
        }
    }

    /**
     * Groups: wcf<N>_user_group, with members in wcf<N>_user_to_group. The
     * names of WoltLab's own are language keys (wcf.acp.group.group3), read
     * from the default language. groupType says which are special: 1
     * Everyone, 2 Guests, 3 Users; one that may use the admin panel is an
     * admin group, one that may moderate a mods' group.
     */
    public static function groups(array $cfg): array
    {
        [$c] = self::prefixes($cfg);

        return [
            'needs' => [$c.'user_group', $c.'user_to_group'],
            'groups' => function (Ctx $ctx) use ($c) {
                $conn = $ctx->src();
                $groups = $conn->table($c.'user_group')->orderBy('groupID')->get();
                $names = self::phrases($conn, $c, $groups->pluck('groupName')->filter(fn ($n) => str_starts_with((string) $n, 'wcf.'))->all());
                $staff = [];
                if ($conn->getSchemaBuilder()->hasTable($c.'user_group_option_value')) {
                    foreach ($conn->table($c.'user_group_option_value as v')->join($c.'user_group_option as o', 'o.optionID', '=', 'v.optionID')
                        ->whereIn('o.optionName', ['admin.general.canUseAcp', 'mod.general.canUseModeration'])->where('v.optionValue', '1')
                        ->get(['v.groupID', 'o.optionName']) as $o) {
                        $staff[(int) $o->groupID][$o->optionName === 'admin.general.canUseAcp' ? 'admin' : 'mod'] = true;
                    }
                }

                return $groups->map(fn ($g) => [
                    'id' => (string) $g->groupID,
                    'name' => $names[(string) $g->groupName] ?? (string) $g->groupName,
                    'color' => preg_match('/color\s*:\s*(#[0-9a-f]{3,6})/i', (string) ($g->userOnlineMarking ?? ''), $m) ? $m[1] : null,
                    'role' => match ((int) $g->groupType) {
                        1 => 'automatic',
                        2 => 'guest',
                        3 => 'member',
                        default => isset($staff[(int) $g->groupID]['admin']) || (int) $g->groupType === 9 ? 'admin' : (isset($staff[(int) $g->groupID]['mod']) ? 'mod' : null),
                    },
                ])->all();
            },
            'members' => function ($after, int $limit, Ctx $ctx) use ($c) {
                $conn = $ctx->src();
                $users = $conn->table($c.'user')->where('userID', '>', (int) $after)->orderBy('userID')->limit($limit)->pluck('userID')->all();
                $pairs = [];
                foreach ($users ? $conn->table($c.'user_to_group')->whereIn('userID', $users)->orderBy('userID')->get() : [] as $r) {
                    $pairs[] = [$r->userID, (string) $r->groupID];
                }

                return ['cursor' => (int) ($users ? end($users) : $after), 'rows' => count($users), 'done' => count($users) < $limit, 'pairs' => $pairs];
            },
        ];
    }

    /** @return array<string,string> language key => its text in the board's default language */
    private static function phrases(ConnectionInterface $conn, string $c, array $keys): array
    {
        if (! $keys || ! $conn->getSchemaBuilder()->hasTable($c.'language_item')) {
            return [];
        }
        $lang = $conn->table($c.'language')->where('isDefault', 1)->value('languageID');

        return $conn->table($c.'language_item')->whereIn('languageItem', $keys)->when($lang, fn ($q) => $q->where('languageID', $lang))
            ->pluck('languageItemValue', 'languageItem')->map(fn ($v) => trim((string) $v))->all();
    }

    /**
     * Profile photos: Suite 6.1+ keeps a member's picture in the file store
     * (`avatarPathname`, relative to the board's folder); before, it was
     * images/avatars/<hash ÷ 2 chars>/<avatar id>-<hash>.<ext>. Birthdays are
     * the "birthday" profile field (YYYY-MM-DD, the year hidden when
     * birthdayShowYear is off). Signatures are HTML, as posts are.
     */
    public static function profiles(array $cfg): array
    {
        [$c] = self::prefixes($cfg);

        return [
            'count' => fn () => (int) Src::connect($cfg)->table($c.'user')->count(),
            'fetch' => function (int $after, int $limit, Ctx $ctx) use ($c) {
                $conn = $ctx->src();
                $sb = $conn->getSchemaBuilder();
                $q = $conn->table($c.'user as u')->select('u.*');
                $fields = $sb->hasTable($c.'user_option') ? $conn->table($c.'user_option')->whereIn('optionName', ['birthday', 'birthdayShowYear'])->pluck('optionID', 'optionName')->all() : [];
                if ($fields && $sb->hasTable($c.'user_option_value')) {
                    $q->leftJoin($c.'user_option_value as ov', 'ov.userID', '=', 'u.userID');
                    foreach ($fields as $name => $id) {
                        $q->addSelect('ov.userOption'.(int) $id.' as '.$name);
                    }
                }
                if (! $sb->hasColumn($c.'user', 'avatarPathname') && $sb->hasTable($c.'user_avatar')) {
                    $q->leftJoin($c.'user_avatar as a', 'a.avatarID', '=', 'u.avatarID')->addSelect('a.avatarExtension', 'a.fileHash as avatarHash');
                }

                return Profiles::page($q, 'u.userID', $after, $limit, function ($u) {
                    $avatar = null;
                    if (trim((string) ($u->avatarPathname ?? '')) !== '' && empty($u->disableAvatar)) {
                        $avatar = ['path' => $u->avatarPathname, 'url' => $u->avatarPathname];
                    } elseif (! empty($u->avatarID) && ! empty($u->avatarHash) && empty($u->disableAvatar)) {
                        $file = substr((string) $u->avatarHash, 0, 2).'/'.$u->avatarID.'-'.$u->avatarHash.'.'.$u->avatarExtension;
                        $avatar = ['root' => 'images/avatars', 'path' => $file, 'url' => 'images/avatars/'.$file];
                    }
                    $birthday = null;
                    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) ($u->birthday ?? ''), $m) && (int) $m[2] && (int) $m[3]) {
                        $year = (int) $m[1] && (string) ($u->birthdayShowYear ?? '1') !== '0' ? (int) $m[1] : null;
                        $birthday = [$year, (int) $m[2], (int) $m[3]];
                    }

                    return ['avatar' => $avatar, 'birthday' => $birthday, 'signature' => empty($u->disableSignature) ? self::html((string) ($u->signature ?? '')) : ''];
                });
            },
        ];
    }

    /**
     * Attachments on posts: wcf<N>_attachment (the forum's post object type).
     * Suite 6.1+ keeps the file in the file store, wcf<N>_file:
     * _data/<public|private>/files/<hash 0-2>/<hash 2-4>/<file id>-<hash>.<ext>,
     * "private" (and the .bin extension) for anything that is not an image.
     * Before, attachments/<hash 0-2>/<attachment id>-<hash>, with .bin on
     * newer boards. A post places one with the attach metacode.
     */
    public static function attachments(array $cfg): array
    {
        [$c] = self::prefixes($cfg);

        return ['fetch' => function (array $ids, Ctx $ctx) use ($c) {
            $conn = $ctx->src();
            $type = $conn->getSchemaBuilder()->hasTable($c.'attachment') ? self::objectType($conn, $c, 'com.woltlab.wcf.attachment.objectType', 'com.woltlab.wbb.post') : null;
            if ($type === null) {
                return [];
            }
            $store = $conn->getSchemaBuilder()->hasColumn($c.'attachment', 'fileID');
            $q = $conn->table($c.'attachment as a')->where('a.objectTypeID', $type)->whereIn('a.objectID', $ids)->orderBy('a.showOrder')->orderBy('a.attachmentID')
                ->select('a.attachmentID', 'a.objectID', 'a.userID', 'a.filename', 'a.fileHash');
            if ($store) {
                $q->leftJoin($c.'file as f', 'f.fileID', '=', 'a.fileID')->addSelect('f.fileID', 'f.filename as fileName', 'f.fileHash as storeHash', 'f.fileExtension');
            }
            $out = [];
            foreach ($q->get() as $a) {
                if ($store && ! empty($a->fileID)) {
                    $hash = (string) $a->storeHash;
                    $path = '_data/'.($a->fileExtension === 'bin' ? 'private' : 'public').'/files/'.substr($hash, 0, 2).'/'.substr($hash, 2, 2).'/'.$a->fileID.'-'.$hash.'.'.$a->fileExtension;
                    $paths = [$path];
                    $name = (string) $a->fileName;
                } else {
                    $hash = (string) $a->fileHash;
                    $legacy = 'attachments/'.substr($hash, 0, 2).'/'.$a->attachmentID.'-'.$hash;
                    $paths = [$legacy.'.bin', $legacy];
                    $name = (string) $a->filename;
                }
                $out[$a->objectID][] = [
                    'id' => (string) $a->attachmentID, 'name' => $name !== '' ? $name : 'attachment-'.$a->attachmentID, 'uid' => $a->userID,
                    'path' => $paths, 'url' => 'index.php?attachment/'.$a->attachmentID.'/',
                ];
            }

            return $out;
        }, 'inline' => '#/(?:index\.php\?)?attachment/\d+#'];
    }

    /**
     * Conversations: wcf<N>_conversation (subject, a draft never sent),
     * wcf<N>_conversation_message and wcf<N>_conversation_to_user, one row
     * per participant, the starter included: leftAt once they left,
     * hideConversation 2 once they deleted it, lastVisitTime for what they
     * have read.
     */
    public static function privateMessages(array $cfg): array
    {
        [$c] = self::prefixes($cfg);
        $has = fn ($conn) => $conn->getSchemaBuilder()->hasTable($c.'conversation_message') && $conn->getSchemaBuilder()->hasTable($c.'conversation_to_user');
        $messages = fn ($conn) => $conn->table($c.'conversation_message as m')->join($c.'conversation as v', 'v.conversationID', '=', 'm.conversationID')->where('v.isDraft', 0);

        return [
            'count' => function () use ($cfg, $has, $messages) {
                $conn = Src::connect($cfg);

                return $has($conn) ? (int) $messages($conn)->count() : 0;
            },
            'fetch' => function (int $after, int $limit, Ctx $ctx) use ($c, $has, $messages) {
                $conn = $ctx->src();
                if (! $has($conn)) {
                    return ['cursor' => $after, 'rows' => 0, 'done' => true, 'messages' => []];
                }
                $rows = $messages($conn)->where('m.messageID', '>', $after)->orderBy('m.messageID')->limit($limit)->get(['m.*', 'v.subject']);
                $who = [];
                foreach ($rows->isNotEmpty() ? $conn->table($c.'conversation_to_user')->whereIn('conversationID', $rows->pluck('conversationID')->unique()->all())->whereNotNull('participantID')->get() : [] as $r) {
                    $who[$r->conversationID][] = $r;
                }
                $out = [];
                foreach ($rows as $m) {
                    $after = (int) $m->messageID;
                    $rs = $who[$m->conversationID] ?? [];
                    $active = array_filter($rs, fn ($r) => (int) ($r->leftAt ?? 0) === 0 && (int) ($r->hideConversation ?? 0) !== 2);
                    $out[] = [
                        'id' => (string) $m->messageID,
                        'conv' => (string) $m->conversationID,
                        'thread' => (string) $m->conversationID,
                        'title' => (string) ($m->subject ?? ''),
                        'uid' => $m->userID,
                        'people' => array_map(fn ($r) => $r->participantID, $rs),
                        'keep' => array_map(fn ($r) => $r->participantID, $active),
                        'unread' => array_map(fn ($r) => $r->participantID, array_filter($active, fn ($r) => (int) ($r->lastVisitTime ?? 0) < (int) $m->time && (int) $r->participantID !== (int) $m->userID)),
                        'html' => self::html($m->message ?? ''),
                        'at' => Src::ts($m->time ?? null),
                    ];
                }

                return ['cursor' => $after, 'rows' => count($rows), 'done' => count($rows) < $limit, 'messages' => $out];
            },
        ];
    }

    /**
     * wcf<N>_poll on a post (the forum's poll object type), its options in
     * showOrder and one wcf<N>_poll_option_vote per member and option.
     * maxVotes 0 or 1 is one choice; WoltLab keeps no vote times.
     */
    public static function polls(array $cfg): array
    {
        [$c, $b] = self::prefixes($cfg);
        $polls = function ($conn) use ($c) {
            $type = $conn->getSchemaBuilder()->hasTable($c.'poll') ? self::objectType($conn, $c, 'com.woltlab.wcf.poll', 'com.woltlab.wbb.post') : null;

            return $type === null ? null : $conn->table($c.'poll')->where('objectTypeID', $type);
        };

        return [
            'count' => function () use ($cfg, $polls) {
                $q = $polls(Src::connect($cfg));

                return $q ? (int) $q->count() : 0;
            },
            'fetch' => function (int $after, int $limit, Ctx $ctx) use ($c, $b, $polls) {
                $conn = $ctx->src();
                if (! $q = $polls($conn)) {
                    return ['cursor' => $after, 'rows' => 0, 'done' => true, 'polls' => []];
                }
                [$rows, $cursor, $done, $n] = Polls::page($q, 'pollID', $after, $limit, $ctx);
                $ids = $rows->pluck('pollID')->all();
                $options = $votes = [];
                foreach ($ids ? $conn->table($c.'poll_option')->whereIn('pollID', $ids)->orderBy('showOrder')->orderBy('optionID')->get() : [] as $o) {
                    $options[$o->pollID][(string) $o->optionID] = ['text' => (string) $o->optionValue, 'count' => (int) $o->votes];
                }
                foreach ($ids ? $conn->table($c.'poll_option_vote')->whereIn('pollID', $ids)->get() : [] as $v) {
                    $votes[$v->pollID][] = [$v->userID, (string) $v->optionID, null];
                }
                $posts = $ids ? $conn->table($b.'post')->whereIn('postID', $rows->pluck('objectID')->all())->get(['postID', 'threadID', 'userID'])->keyBy('postID') : collect();

                $out = [];
                foreach ($rows as $poll) {
                    $post = $posts->get($poll->objectID);
                    if (! $post) {
                        continue;
                    }
                    $out[] = [
                        'id' => (string) $poll->pollID,
                        'topic' => (string) $post->threadID,
                        'question' => (string) $poll->question,
                        'uid' => $post->userID,
                        'at' => Src::ts($poll->time ?? null),
                        'ends' => Polls::at($poll->endTime ?? 0),
                        'max' => max(1, (int) $poll->maxVotes),
                        'public' => (bool) ($poll->isPublic ?? false),
                        'change' => (bool) ($poll->isChangeable ?? false),
                        'options' => $options[$poll->pollID] ?? [],
                        'votes' => $votes[$poll->pollID] ?? [],
                    ];
                }

                return ['cursor' => $cursor, 'rows' => $n, 'done' => $done, 'polls' => $out];
            },
        ];
    }
}
