import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import Switch from 'flarum/common/components/Switch';
import extractText from 'flarum/common/utils/extractText';
import {
  testConnection,
  uploadDump,
  startImport,
  startSync,
  stepImport,
  importStatus,
  resetImport,
  resumeImport,
  type ImportStatus,
  type TestResult,
  type SourceConfig,
  type SyncInfo,
} from '../../common/api';

declare const m: any;
const t = (k: string, p?: any): any => app.translator.trans('ernestdefoe-importer.admin.' + k, p);
// Row-count keys the server sends (test counts + import summary); anything else shows as-is.
const COUNTS = [
  'users',
  'categories',
  'topics',
  'posts',
  'skipped',
  'edited',
  'kept',
  'messages',
  'conversations',
  'pm_groups_skipped',
  'polls',
  'poll_votes',
  'polls_skipped',
  'likes',
  'likes_skipped',
  'reactions',
  'reactions_skipped',
  'reactions_pictures',
  'groups_created',
  'groups_mapped',
  'groups_skipped',
  'group_members',
  'avatars',
  'avatars_missing',
  'avatars_refused',
  'birthdays',
  'birthdays_skipped',
  'signatures',
  'signatures_skipped',
  'attachments',
  'attachments_missing',
  'attachments_refused',
  'empty_removed',
  'pruned_tags',
];
// Flags in the summary rather than counts, and the reasons groups were skipped: explained in the closing line instead.
const HIDDEN = ['pms_unavailable', 'polls_unavailable', 'reactions_unavailable', 'likes_unavailable'];
const hidden = (k: string): boolean => HIDDEN.includes(k) || k.startsWith('groups_skipped_');
const enabled = (id: string): boolean => {
  try {
    return JSON.parse(app.data.settings.extensions_enabled || '[]').includes(id);
  } catch (e) {
    return false;
  }
};
const countLabel = (k: string): any => (COUNTS.includes(k) ? t('count.' + k) : k);

interface Source {
  label: string;
  driver: string;
  prefix?: string;
  needsPrefix?: boolean;
  port?: string;
  noUsername?: boolean; // Redis auth uses the password only
  noUpload?: boolean; // dump-upload only supports mysqldump → hide for pgsql/redis
}

// Kept in step with Importers\Registry::catalog() on the PHP side.
const SOURCES: Record<string, Source> = {
  phpbb: { label: 'phpBB 3.x', driver: 'mysql', prefix: 'phpbb_', needsPrefix: true, port: '3306' },
  xenforo: { label: 'XenForo 1.x / 2.x', driver: 'mysql', port: '3306' },
  vbulletin: { label: 'vBulletin 3.x / 4.x / 5.x', driver: 'mysql', prefix: '', needsPrefix: true, port: '3306' },
  mybb: { label: 'MyBB 1.8.x', driver: 'mysql', prefix: 'mybb_', needsPrefix: true, port: '3306' },
  smf: { label: 'SMF 2.0 / 2.1', driver: 'mysql', prefix: 'smf_', needsPrefix: true, port: '3306' },
  vanilla: { label: 'Vanilla Forums', driver: 'mysql', prefix: 'GDN_', needsPrefix: true, port: '3306' },
  invision: { label: 'Invision Community (IP.Board)', driver: 'mysql', port: '3306' },
  convoro: { label: 'Convoro', driver: 'mysql', port: '3306' },
  discourse: { label: 'Discourse (PostgreSQL)', driver: 'pgsql', port: '5432', noUpload: true },
  nodebb: { label: 'NodeBB (Redis)', driver: 'redis', port: '6379', noUsername: true, noUpload: true },
  // Upload stays enabled: a direct connection needs pdo_sqlsrv, which most
  // hosts don't have, so uploading an export is the usual route here.
  webwiz: { label: 'Web Wiz Forums (SQL Server)', driver: 'sqlsrv', prefix: 'tbl', needsPrefix: true, port: '1433' },
  woltlab: { label: 'WoltLab Suite (Burning Board)', driver: 'mysql', prefix: 'wcf1_', needsPrefix: true, port: '3306' },
};

/**
 * The import wizard. Two ways in: connect to a live source DB, or upload a
 * database dump (.sql / .sql.gz / .sqlite) for hosts that only hand you a file.
 * The import itself runs as a loop of small "step" requests — no timeout, no
 * queue worker required — and resumes after a reload.
 */
export default class ImporterPage extends Component {
  source = 'phpbb';
  mode: 'connect' | 'upload' = 'connect';
  config: SourceConfig = { host: '127.0.0.1', port: '3306', database: '', username: '', password: '', prefix: 'phpbb_' };
  file: File | null = null;
  handle: string | null = null;
  testing = false;
  uploading = false;
  testResult: TestResult | null = null;
  starting = false;
  status: ImportStatus = {};
  runId: number | null = null;
  stopped = false;
  syncInfo: SyncInfo | null = null;
  syncMode = false;
  pms = true;

  oninit(vnode: any) {
    super.oninit(vnode);
    importStatus().then((s) => {
      this.syncInfo = s.syncInfo || null;
      m.redraw();
      if (s.runId && s.running) {
        this.status = s;
        this.runId = s.runId;
        this.loop();
        m.redraw();
      }
    });
  }

  onremove() {
    this.stopped = true;
  }

  cfg(): SourceConfig {
    // A sync keeps the driver the import used (an import from a converted dump reads SQLite).
    return { ...this.config, driver: (this.syncMode && this.config.driver) || SOURCES[this.source].driver, private_messages: this.pms ? '1' : '0' };
  }

  pickSource(key: string) {
    this.source = key;
    this.testResult = null;
    this.handle = null;
    const s = SOURCES[key];
    this.config.prefix = s.prefix || '';
    this.config.port = s.port || '3306';
    if (s.noUpload) this.mode = 'connect';
  }

  /** Open the wizard on the last import's settings, to sync it. */
  openSync() {
    const info = this.syncInfo!;
    this.pickSource(info.source);
    this.config = { ...this.config, ...info.config, password: '' };
    this.mode = info.upload ? 'upload' : 'connect';
    this.syncMode = true;
    this.status = {};
    this.runId = null;
  }

  setMode(mode: 'connect' | 'upload') {
    this.mode = mode;
    this.testResult = null;
    this.handle = null;
  }

  test() {
    this.testing = true;
    this.testResult = null;
    testConnection(this.source, this.cfg())
      .then((r) => (this.testResult = r))
      .catch(() => (this.testResult = { ok: false, error: t('test_failed') }))
      .finally(() => {
        this.testing = false;
        m.redraw();
      });
  }

  upload() {
    if (!this.file) return;
    this.uploading = true;
    this.testResult = null;
    this.handle = null;
    uploadDump(this.source, this.config.prefix || '', this.file)
      .then((r) => {
        this.testResult = r;
        if (r.ok && r.handle) this.handle = r.handle;
      })
      .catch(() => (this.testResult = { ok: false, error: t('upload_failed') }))
      .finally(() => {
        this.uploading = false;
        m.redraw();
      });
  }

  start() {
    if (!confirm(this.syncMode ? t('sync.confirm') : t('confirm_start'))) return;
    const config: SourceConfig =
      this.mode === 'upload'
        ? {
            file: this.handle!,
            prefix: this.config.prefix,
            assets_base: this.config.assets_base,
            files_path: this.config.files_path,
            private_messages: this.pms ? '1' : '0',
          }
        : this.cfg();
    this.starting = true;
    (this.syncMode ? startSync(config) : startImport(this.source, config))
      .then((s) => {
        this.runId = s.runId ?? null;
        this.status = s;
        this.loop();
      })
      .catch((e: any) => {
        const msg = e && e.response && e.response.error ? e.response.error : t('start_failed');
        this.status = { running: false, failed: true, percent: 0, status: msg };
      })
      .finally(() => {
        this.starting = false;
        m.redraw();
      });
  }

  async loop() {
    const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
    while (this.runId && this.status && this.status.running && !this.stopped) {
      try {
        const s = await stepImport(this.runId);
        this.status = s;
        if (s.done) importStatus().then((r) => (this.syncInfo = r.syncInfo || null));
        m.redraw();
        await sleep(s.skipped ? 1200 : 250);
      } catch (e: any) {
        const msg = e && e.response && e.response.error ? e.response.error : t('start_failed');
        this.status = { ...this.status, running: false, failed: true, status: msg };
        m.redraw();
        break;
      }
    }
  }

  /** Pick a failed run up at the step that failed (after the cause is fixed). */
  resume() {
    if (!this.runId) return;
    this.starting = true;
    resumeImport(this.runId, this.config.password)
      .then((s) => {
        this.status = s;
        this.loop();
      })
      .catch((e: any) => {
        const msg = e && e.response && e.response.error ? e.response.error : t('start_failed');
        this.status = { ...this.status, running: false, failed: true, status: msg };
      })
      .finally(() => {
        this.starting = false;
        m.redraw();
      });
  }

  /** Back to the wizard. A finished run is kept — its map is what syncs and redirects read; a failed one is cleared. */
  reset() {
    const clear = () => {
      this.runId = null;
      this.status = {};
      this.testResult = null;
      this.handle = null;
      this.file = null;
      this.syncMode = false;
      m.redraw();
    };
    if (this.status.done) clear();
    else resetImport(this.runId ?? undefined).then(clear);
  }

  view() {
    const running = !!this.status.running;
    const done = !!this.status.done;
    const failed = !!this.status.failed;
    const src = SOURCES[this.source];
    const canStart = this.syncMode
      ? this.mode === 'connect' || !!this.handle
      : !!this.testResult && this.testResult.ok && (this.mode === 'connect' || !!this.handle);

    return m('.ImporterPage', [
      m('.ImporterPage-intro', [m('h2', t('title')), m('p.helpText', t('intro'))]),

      !running &&
        !done &&
        !failed &&
        m('.ImporterPage-wizard', [
          this.renderSyncIntro(),
          m('.Form-group', [
            m('label', t('source')),
            m(
              'select.FormControl',
              { value: this.source, disabled: this.syncMode, onchange: (e: any) => this.pickSource(e.target.value) },
              Object.keys(SOURCES).map((k) => m('option', { value: k }, SOURCES[k].label))
            ),
          ]),

          // mode toggle (upload is mysqldump-only, so hidden for Redis/PostgreSQL sources)
          !src.noUpload &&
            !this.syncMode &&
            m('.ImporterPage-modes', { role: 'tablist' }, [
              m(
                'button',
                {
                  type: 'button',
                  role: 'tab',
                  'aria-selected': this.mode === 'connect',
                  className: 'ImporterPage-mode' + (this.mode === 'connect' ? ' is-active' : ''),
                  onclick: () => this.setMode('connect'),
                },
                [m('i.fas.fa-database'), t('mode_connect')]
              ),
              m(
                'button',
                {
                  type: 'button',
                  role: 'tab',
                  'aria-selected': this.mode === 'upload',
                  className: 'ImporterPage-mode' + (this.mode === 'upload' ? ' is-active' : ''),
                  onclick: () => this.setMode('upload'),
                },
                [m('i.fas.fa-file-arrow-up'), t('mode_upload')]
              ),
            ]),

          this.mode === 'connect'
            ? m('.ImporterPage-conn', [
                this.field('host', t('host'), 'text'),
                this.field('port', t('port'), 'text', '90px'),
                this.field('database', src.driver === 'redis' ? t('database_redis') : t('database'), 'text'),
                !src.noUsername && this.field('username', t('username'), 'text'),
                this.field('password', t('password'), 'password'),
                this.syncMode && m('p.helpText.ImporterPage-full', t('sync.password_help')),
                src.needsPrefix && this.field('prefix', t('prefix'), 'text', '160px'),
              ])
            : m('.ImporterPage-upload', [
                m('.Form-group', [
                  m('label', t('dump_file')),
                  m('input.FormControl.ImporterPage-file', {
                    type: 'file',
                    accept: '.sql,.sql.gz,.gz,.sqlite,.sqlite3,.db',
                    onchange: (e: any) => (this.file = e.target.files[0] || null),
                  }),
                  m('p.helpText', t('dump_help')),
                ]),
                src.needsPrefix && this.field('prefix', t('prefix'), 'text', '160px'),
              ]),

          m('.ImporterPage-conn.ImporterPage-files', [
            this.field('assets_base', t('assets_base'), 'url'),
            this.field('files_path', t('files_path'), 'text'),
            m('p.helpText.ImporterPage-full', t('files_help')),
          ]),

          this.renderMessages(),

          m('.ImporterPage-actions', [
            this.mode === 'connect'
              ? m(Button, { className: 'Button', loading: this.testing, onclick: () => this.test() }, t('test'))
              : m(Button, { className: 'Button', loading: this.uploading, disabled: !this.file, onclick: () => this.upload() }, t('upload')),
            m(
              Button,
              { className: 'Button Button--primary', loading: this.starting, disabled: !canStart, onclick: () => this.start() },
              this.syncMode ? t('sync.start') : t('start')
            ),
            this.syncMode && m(Button, { className: 'Button Button--link', onclick: () => (this.syncMode = false) }, t('sync.cancel')),
          ]),

          this.testResult && this.renderTestResult(this.testResult),
          m('p.helpText.ImporterPage-note', t('shared_note')),
        ]),

      (running || done || failed) && this.renderProgress(running, done, failed),
    ]);
  }

  /** The offer to sync the last import (or, once accepted, what the form below is for). */
  renderSyncIntro() {
    const info = this.syncInfo;
    if (!info) return null;
    const label = SOURCES[info.source]?.label || info.source;
    return m('.ImporterPage-sync', [
      m('h3', t('sync.title')),
      m('p.helpText', t(info.messagesOnly ? 'sync.messages_only_intro' : 'sync.intro', { source: label })),
      info.last && m('p.helpText', t('sync.last', { date: new Date(info.last.replace(' ', 'T') + 'Z').toLocaleString() })),
      this.syncMode
        ? m('p.helpText', info.upload ? t('sync.upload_help') : null)
        : m(Button, { className: 'Button Button--primary', icon: 'fas fa-rotate', onclick: () => this.openSync() }, t('sync.open')),
    ]);
  }

  /** Whether private messages come across: on by default when Messages is enabled. */
  renderMessages() {
    if (!enabled('flarum-messages')) return m('p.helpText.ImporterPage-pms', t('pm.unavailable'));
    return m('.Form-group.ImporterPage-pms', [
      m(Switch, { state: this.pms, onchange: (v: boolean) => (this.pms = v) }, t('pm.include')),
      m('p.helpText', t('pm.help')),
      this.pms && !enabled('ernestdefoe-group-messages') && m('p.helpText', t('pm.no_groups')),
    ]);
  }

  field(key: keyof SourceConfig, label: string, type: string, width?: string) {
    return m('.Form-group.ImporterPage-field', { style: width ? `max-width:${width}` : '' }, [
      m('label', label),
      m('input.FormControl', { type, value: (this.config as any)[key] ?? '', oninput: (e: any) => ((this.config as any)[key] = e.target.value) }),
    ]);
  }

  renderTestResult(r: TestResult) {
    if (!r.ok) return m('.Alert.Alert--error.ImporterPage-result', r.error || t('test_failed'));
    const counts = r.counts || {};
    return m('.Alert.Alert--success.ImporterPage-result', [
      m('strong', t('test_ok')),
      m(
        '.ImporterPage-counts',
        Object.keys(counts).map((k) => m('span.ImporterPage-count', [m('b', counts[k].toLocaleString()), ' ', countLabel(k)]))
      ),
      r.editor ? m('p.ImporterPage-editor', t('editor', { editor: r.editor })) : null,
    ]);
  }

  renderProgress(running: boolean, done: boolean, failed: boolean) {
    const pct = Math.max(0, Math.min(100, this.status.percent || 0));
    const summary = this.status.summary || {};
    return m('.ImporterPage-progress', [
      m('.ImporterPage-progressHead', [
        m(
          'strong',
          running ? t(this.status.sync ? 'sync.running' : 'running') : failed ? t('failed') : t(this.status.sync ? 'sync.complete' : 'complete')
        ),
        m('span.ImporterPage-pct', pct + '%'),
      ]),
      m('.ImporterPage-bar', m('.ImporterPage-barFill', { className: failed ? 'is-failed' : '', style: `width:${pct}%` })),
      m('p.ImporterPage-status', this.status.status || ''),
      Object.keys(summary).length > 0 &&
        m(
          '.ImporterPage-counts',
          Object.keys(summary)
            .filter((k) => !hidden(k))
            .map((k) => m('span.ImporterPage-count', [m('b', (summary[k] || 0).toLocaleString()), ' ', countLabel(k)]))
        ),
      this.status.lastStatus && m('p.helpText', this.status.lastStatus),
      (done || failed) &&
        m('.ImporterPage-actions', [
          done &&
            this.syncInfo &&
            m(Button, { className: 'Button Button--primary', icon: 'fas fa-rotate', onclick: () => this.openSync() }, t('sync.open')),
          failed &&
            this.runId &&
            this.mode === 'connect' &&
            m('input.FormControl.ImporterPage-resumePassword', {
              type: 'password',
              autocomplete: 'off',
              placeholder: extractText(t('password')),
              value: this.config.password,
              oninput: (e: any) => (this.config.password = e.target.value),
            }),
          failed &&
            this.runId &&
            m(
              Button,
              { className: 'Button Button--primary', icon: 'fas fa-play', loading: this.starting, onclick: () => this.resume() },
              t('resume')
            ),
          m(Button, { className: 'Button', onclick: () => this.reset() }, t('import_another')),
        ]),
      failed && this.runId && m('p.helpText', t('resume_help')),
    ]);
  }
}
