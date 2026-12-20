import { app } from '@flarum/core/admin';
import type Mithril from 'mithril';
import type { SettingsComponentOptions } from 'flarum/admin/components/AdminPage';

const id = 'smartteachcn-aliyun-sms';
const label = (key: string) => app.translator.trans(id + '.admin.' + key);

type Registry = {
  for(extension: string): { registerSetting(setting: SettingsComponentOptions | (() => Mithril.Children)): void };
};

type State = { status: string; source: string; stored: boolean };

function Credentials() {
  const state = (app.data as typeof app.data & { aliyunSms: State }).aliyunSms;
  let editing = state.source === 'missing';
  let busy = false;
  let feedback = '';

  async function update(clear: boolean) {
    if (busy || (clear && !window.confirm(String(label('clear_confirm'))))) return;
    let body: string | undefined;
    if (!clear) {
      const key = document.getElementById('AliyunSms-id') as HTMLInputElement;
      const secret = document.getElementById('AliyunSms-secret') as HTMLInputElement;
      if (!key.value.trim() || !secret.value.trim()) {
        feedback = 'enter_both';
        return;
      }
      body = JSON.stringify({ accessKeyId: key.value.trim(), accessKeySecret: secret.value.trim() });
      secret.value = '';
    }

    busy = true;
    feedback = '';
    try {
      // Keep the body out of Flarum's settings cache and request error dialogs.
      const response = await fetch(app.forum.attribute('apiUrl') + '/' + id + '/credentials', {
        method: clear ? 'DELETE' : 'POST',
        mode: 'same-origin',
        redirect: 'error',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': app.session.csrfToken! },
        body,
      });
      if (!response.ok) {
        feedback = response.status === 422 ? 'enter_both' : 'credentials_error';
        return;
      }
      Object.assign(state, await response.json());
      editing = false;
      feedback = clear ? 'cleared' : 'saved';
    } catch {
      feedback = 'credentials_error';
    } finally {
      busy = false;
      m.redraw();
    }
  }

  return {
    view() {
      const writable = ['missing', 'stored', 'unreadable'].includes(state.source) && window.isSecureContext;
      const toggle = () => {
        editing = !editing;
        feedback = '';
      };
      return m('.AliyunSms-credentials', [
        m('.AliyunSms-status', { role: 'status' }, [
          m('strong', [
            m('i.fas', { className: state.status === 'configured' ? 'fa-check-circle' : 'fa-exclamation-circle', 'aria-hidden': true }),
            label(state.status),
          ]),
          m('.helpText', label('status_help')),
        ]),
        m('strong', label('credentials')),
        m('.helpText', label('source_' + state.source)),
        !window.isSecureContext && m('.helpText', label('https_required')),
        writable &&
          editing &&
          m(
            '.AliyunSms-inputs',
            {
              onkeydown: (e: KeyboardEvent) => {
                if (e.key === 'Enter') {
                  e.preventDefault();
                  update(false);
                }
              },
            },
            [
              m('label[for=AliyunSms-id]', 'AccessKey ID'),
              m('input.FormControl#AliyunSms-id', { autocomplete: 'off', spellcheck: false, disabled: busy, maxlength: 256 }),
              m('label[for=AliyunSms-secret]', 'AccessKey Secret'),
              m('input.FormControl#AliyunSms-secret[type=password]', { autocomplete: 'new-password', disabled: busy, maxlength: 256 }),
              m('.helpText', label('credentials_help')),
            ]
          ),
        m('.AliyunSms-actions', [
          writable &&
            editing &&
            m('button.Button.Button--primary[type=button]', { disabled: busy, onclick: () => update(false) }, label('save_keys')),
          writable &&
            m('button.Button[type=button]', { disabled: busy, onclick: toggle }, label(editing ? 'cancel' : state.stored ? 'replace' : 'add')),
          state.stored && !editing && m('button.Button.Button--danger[type=button]', { disabled: busy, onclick: () => update(true) }, label('clear')),
        ]),
        feedback && m('p[role=status]', label(feedback)),
      ]);
    },
  };
}

app.initializers.add(id, () => {
  // Flarum 2 renamed extensionData to registry.
  const admin = app as typeof app & { registry?: Registry; extensionData: Registry };
  const page = (admin.registry ?? admin.extensionData).for(id);
  page.registerSetting(() => m(Credentials));
  page.registerSetting({ setting: id + '.sign_name', type: 'text', label: label('sign_name'), required: true });
  page.registerSetting({
    setting: id + '.template_id',
    type: 'text',
    label: label('template_id'),
    help: label('template_help'),
    placeholder: 'SMS_123456789',
    required: true,
  });
  page.registerSetting({
    setting: id + '.purpose_templates',
    type: 'textarea',
    label: label('purpose_templates'),
    help: label('purpose_help'),
    placeholder: '{"gdpr.erasure": "SMS_123456789"}',
    rows: 3,
    spellcheck: false,
    className: 'AliyunSms-templates',
  });
  for (const key of ['ttl', 'resend_interval', 'max_attempts']) {
    page.registerSetting({
      setting: id + '.' + key,
      type: 'number',
      label: label(key),
      min: 1,
      max: key === 'max_attempts' ? 100 : 86400,
      required: true,
    });
  }
});
