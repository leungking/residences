import app from 'flarum/forum/app';
import Component from 'flarum/common/Component';
import { extend } from 'flarum/common/extend';
import User from 'flarum/common/models/User';
import LinkButton from 'flarum/common/components/LinkButton';
import PostsUserPage from 'flarum/forum/components/PostsUserPage';
import SessionDropdown from 'flarum/forum/components/SessionDropdown';
import Notification from 'flarum/forum/components/Notification';
import NotificationGrid from 'flarum/forum/components/NotificationGrid';
import m from 'mithril';

const SOURCE_LABELS: Record<string, string> = {
  owner: '业主邀请链接',
  resident: '住户邀请链接',
  merchant: '商家邀请链接',
  official: '公务邀请链接',
  guest: '限时邀请链接',
};

// Invite links carry the code in ?invite=; opening one (guest) pops
// the sign-up modal with the code applied in the background — the
// sign-up form itself shows no invite-code field.
function inviteLink(code: string): string {
  return window.location.origin + '/?invite=' + encodeURIComponent(code);
}

function pendingInviteCode(): string {
  try {
    return sessionStorage.getItem('hooey-invite-code') || '';
  } catch (e) {
    return '';
  }
}

// One shared house-line format, used by both /my-houses and the
// profile-page section so the two can never drift apart.
const ROLE_LABELS: Record<string, string> = { owner: '业主', family: '家属', tenant: '租户' };
const MEMBERSHIP_STATUS_LABELS: Record<string, string> = { active: '', pending: '待审核', revoked: '已撤销' };

function houseLine(h: any): string {
  const source = h.source_type ? SOURCE_LABELS[h.source_type] : null;
  const role = h.role && h.role !== 'owner' ? ROLE_LABELS[h.role] : null;
  const status = h.status ? MEMBERSHIP_STATUS_LABELS[h.status] : null;
  return (
    `${h.community}${h.building}${h.unit}${h.room_no} · ${h.layout_name || ''} · ${h.forecast_area ? h.forecast_area + '㎡' : ''}` +
    (role ? ` · ${role}` : '') +
    (status ? ` · ${status}` : '') +
    (source ? ` · 认证来源：${source}` : '')
  );
}

// Full house-information card for /my-houses: the owner's own certified
// house with layout, areas, unit price and the sale total prominent.
// Only ever rendered from /api/hooey/my-residences (actor-scoped), so
// no other user can see these details.
function houseInfoCard(h: any) {
  const total = Number(h.sale_total_price || 0);
  const money = (v: any) =>
    '¥' + Number(v).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const row = (label: string, value: string) =>
    m('div', { style: 'display:flex; justify-content:space-between; gap:12px; padding:6px 0; border-bottom:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent);' }, [
      m('span', { style: 'color:var(--muted-color);' }, label),
      m('span', { style: 'text-align:right;' }, value),
    ]);
  const role = h.role ? ROLE_LABELS[h.role] || h.role : null;
  const status = h.status ? MEMBERSHIP_STATUS_LABELS[h.status] : null;
  const source = h.source_type ? SOURCE_LABELS[h.source_type] : null;
  return m('div.HooeyHouseCard', { style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); border-radius:8px; padding:14px; background:var(--control-bg); font-size:16px;' }, [
    m('div', { style: 'display:flex; flex-wrap:wrap; justify-content:space-between; gap:8px; align-items:baseline;' }, [
      m('strong', { style: 'font-size:18px;' }, `${h.community}${h.building}${h.unit}${h.room_no}`),
      h.layout_name ? m('span', { style: 'background:#0e7c86; color:#fff; border-radius:12px; padding:2px 10px; font-size:14px;' }, h.layout_name) : null,
    ]),
    total > 0
      ? m('div', { style: 'margin:10px 0;' }, [
          m('div', { style: 'color:var(--muted-color); font-size:14px;' }, '销售总价'),
          m('div', { style: 'font-size:26px; font-weight:bold; color:color-mix(in srgb, var(--primary-color) 55%, var(--text-color));' }, money(total)),
          m('div', { style: 'color:var(--muted-color); font-size:14px;' }, `约 ${(total / 10000).toLocaleString('zh-CN', { maximumFractionDigits: 2 })} 万元`),
        ])
      : null,
    Number(h.unit_price) > 0 ? row('单价', money(h.unit_price) + '/㎡') : null,
    h.forecast_area ? row('预测绘面积', h.forecast_area + '㎡') : null,
    h.inner_area ? row('套内面积', h.inner_area + '㎡') : null,
    h.shared_area ? row('分摊面积', h.shared_area + '㎡') : null,
    h.remark ? row('房屋状态', h.remark) : null,
    row('认证状态', (status ? status : '已认证') + (role ? ` · ${role}` : '') + (source ? ` · 认证来源：${source}` : '')),
    h.certified_at ? row('认证时间', String(h.certified_at).slice(0, 10)) : null,
    h.expires_at ? row('认证到期', String(h.expires_at).slice(0, 10)) : null,
  ]);
}

// Flarum 2.1 app.confirm() returns a Promise<boolean>; fall back to
// window.confirm on older cores.
async function confirmAction(message: string): Promise<boolean> {
  const a: any = app as any;
  if (a && typeof a.confirm === 'function') {
    try {
      return !!(await a.confirm(message));
    } catch (e) {
      return false;
    }
  }
  return window.confirm(message);
}

// ---- Personal loan section (per verified house on /my-houses) ----
// Mirrors the old site's mortgage module: saved plans, schedule summary,
// early-repayment trials, commercial-to-fund conversions, per-plan rate
// history, and next-repayment reminders. All data is actor-scoped on the
// server: a plan is only ever returned for its owner, and a plan can only
// be created for a house the actor is certified for. This section is
// mounted on /my-houses only — never on profile pages — so no loan data
// can appear where another user could see it.

const INPUT_STYLE: Record<string, string> = {
  width: '100%',
  boxSizing: 'border-box',
  fontSize: '16px',
  color: 'var(--text-color)',
  backgroundColor: 'var(--body-bg)',
  border: '1px solid color-mix(in srgb, var(--muted-color) 35%, transparent)',
  borderRadius: '6px',
  padding: '10px 12px',
};

// Same robust select style as the admin settings dropdowns (appearance
// none + drawn arrow + 48px height): native menulist buttons clip CJK
// text on mobile, this one does not.
const SELECT_STYLE: Record<string, string> = {
  width: '100%',
  boxSizing: 'border-box',
  color: 'var(--text-color)',
  backgroundColor: 'var(--body-bg)',
  border: '1px solid color-mix(in srgb, var(--muted-color) 35%, transparent)',
  borderRadius: '6px',
  height: '48px',
  padding: '0 36px 0 12px',
  fontSize: '16px',
  lineHeight: 'normal',
  appearance: 'none',
  WebkitAppearance: 'none',
  backgroundImage:
    "url(\"data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'><path d='M1 1l5 5 5-5' fill='none' stroke='%23111827' stroke-width='2'/></svg>\")",
  backgroundRepeat: 'no-repeat',
  backgroundPosition: 'right 12px center',
  backgroundSize: '12px 8px',
};

const LOAN_MODE_LABELS: Record<string, string> = {
  commercial: '商贷',
  combined: '组合贷',
  gjj: '纯公积金',
};

const METHOD_LABELS: Record<string, string> = {
  equal_installment: '等额本息',
  equal_principal: '等额本金',
};

const EARLY_MODE_LABELS: Record<string, string> = {
  reduce_payment: '减少月供',
  shorten_term: '缩短年限',
};

function fmtMoney(n: any): string {
  const v = Number(n || 0);
  return '¥' + v.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function fmtRate(n: any): string {
  return Number(n || 0).toFixed(3) + '%';
}

function daysUntil(dateStr: string): number {
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const d = new Date(dateStr + 'T00:00:00');
  return Math.round((d.getTime() - today.getTime()) / 86400000);
}

function apiError(err: any): string {
  try {
    const detail = err && err.response && err.response.errors && err.response.errors[0] && err.response.errors[0].detail;
    if (detail) return detail;
  } catch (e) {
    // fall through
  }
  return '请求失败，请稍后再试。';
}

function emptyPlanForm(): any {
  return {
    name: '',
    loan_mode: 'commercial',
    total_price: '',
    loan_total: '1000000',
    commercial_amount: '',
    commercial_rate: '3.05',
    gjj_amount: '',
    gjj_rate: '2.85',
    term_months: '360',
    method: 'equal_installment',
    first_repayment_date: '',
  };
}

function planToForm(plan: any): any {
  return {
    name: plan.name || '',
    loan_mode: plan.loan_mode,
    total_price: plan.total_price ? String(plan.total_price) : '',
    loan_total: String(plan.loan_total),
    commercial_amount: plan.commercial_amount ? String(plan.commercial_amount) : '',
    commercial_rate: String(plan.commercial_rate),
    gjj_amount: plan.gjj_amount ? String(plan.gjj_amount) : '',
    gjj_rate: String(plan.gjj_rate),
    term_months: String(plan.term_months),
    method: plan.method,
    first_repayment_date: plan.first_repayment_date || '',
  };
}

// Effective commercial/fund split for the form: commercial mode puts the
// whole loan in commercial, gjj mode in fund, combined uses the entered
// fund amount (blank = min(provident cap, loan total); cap comes from the
// mortgage-calc setting serialized to the forum) and the remainder in
// commercial.
function providentCap(): number {
  const v = Number((app as any).forum?.attribute?.('hooeyMortgageProvidentCap'));
  return v > 0 ? v : 700000;
}

function formAmounts(form: any): { commercial: number; gjj: number } {
  const total = Number(form.loan_total || 0);
  if (form.loan_mode === 'commercial') return { commercial: total, gjj: 0 };
  if (form.loan_mode === 'gjj') return { commercial: 0, gjj: total };
  const gjj = form.gjj_amount !== '' ? Number(form.gjj_amount) : Math.min(providentCap(), total);
  return { commercial: total - gjj, gjj };
}

class HouseLoanSection extends Component {
  house: any;
  feed: any;
  plans: any[] = [];
  loading: boolean = true;
  error: string | null = null;
  notice: string | null = null;
  formOpen: boolean = false;
  editingId: number | null = null;
  form: any = emptyPlanForm();
  formBusy: boolean = false;
  formError: string | null = null;
  detailId: number | null = null;
  detail: any = null;
  detailLoading: boolean = false;
  showSchedule: boolean = false;
  earlyForm: any = { repay_date: '', amount: '', mode: 'reduce_payment' };
  convForm: any = { convert_date: '', amount: '', gjj_rate: '2.85' };
  rateForm: any = { part_key: 'commercial', effective_date: '', new_rate: '' };
  trialBusy: string | null = null;
  trialError: string | null = null;

  oninit(vnode: any) {
    super.oninit(vnode);
    this.house = vnode.attrs.house;
    this.feed = vnode.attrs.feed;
    this.loadPlans();
  }

  loadPlans() {
    this.loading = true;
    (app as any)
      .request({ method: 'GET', url: '/api/hooey/mortgages?residence_id=' + this.house.id })
      .then(
        (res: any) => {
          this.plans = res.data || [];
          this.loading = false;
          m.redraw();
        },
        (err: any) => {
          this.error = apiError(err);
          this.loading = false;
          m.redraw();
        }
      );
  }

  openNewForm() {
    this.form = emptyPlanForm();
    // Prefill the house total price from the certified house data so
    // the down payment can be derived; still editable / clearable.
    if (Number(this.house.sale_total_price) > 0) {
      this.form.total_price = String(this.house.sale_total_price);
    }
    this.editingId = null;
    this.formError = null;
    this.formOpen = true;
  }

  openEditForm(plan: any) {
    this.form = planToForm(plan);
    this.editingId = plan.id;
    this.formError = null;
    this.formOpen = true;
    this.detailId = null;
    this.detail = null;
  }

  submitForm() {
    const amounts = formAmounts(this.form);
    const body: any = {
      residence_id: this.house.id,
      name: this.form.name,
      loan_mode: this.form.loan_mode,
      total_price: this.form.total_price === '' ? 0 : Number(this.form.total_price),
      loan_total: Number(this.form.loan_total),
      commercial_amount: amounts.commercial,
      commercial_rate: Number(this.form.commercial_rate),
      gjj_amount: amounts.gjj,
      gjj_rate: Number(this.form.gjj_rate),
      term_months: Number(this.form.term_months),
      method: this.form.method,
      first_repayment_date: this.form.first_repayment_date,
    };
    this.formBusy = true;
    this.formError = null;
    const req = this.editingId
      ? (app as any).request({ method: 'PATCH', url: '/api/hooey/mortgages/' + this.editingId, body })
      : (app as any).request({ method: 'POST', url: '/api/hooey/mortgages', body });
    req.then(
      () => {
        this.formBusy = false;
        this.formOpen = false;
        this.notice = this.editingId ? '方案已保存。' : '方案已创建。';
        this.loadPlans();
        m.redraw();
      },
      (err: any) => {
        this.formBusy = false;
        this.formError = apiError(err);
        m.redraw();
      }
    );
  }

  async deletePlan(plan: any) {
    if (!(await confirmAction('确定删除该贷款方案吗？相关的提前还款、商转公与利率记录会一并删除。'))) return;
    (app as any)
      .request({ method: 'DELETE', url: '/api/hooey/mortgages/' + plan.id })
      .then(
        () => {
          if (this.detailId === plan.id) {
            this.detailId = null;
            this.detail = null;
          }
          this.notice = '方案已删除。';
          this.loadPlans();
          m.redraw();
        },
        (err: any) => {
          this.notice = apiError(err);
          m.redraw();
        }
      );
  }

  toggleDetail(plan: any) {
    if (this.detailId === plan.id) {
      this.detailId = null;
      this.detail = null;
      return;
    }
    this.detailId = plan.id;
    this.detailLoading = true;
    this.showSchedule = false;
    this.earlyForm = { repay_date: '', amount: '', mode: 'reduce_payment' };
    this.convForm = { convert_date: '', amount: '', gjj_rate: '2.85' };
    this.rateForm = { part_key: 'commercial', effective_date: '', new_rate: '' };
    this.trialError = null;
    (app as any)
      .request({ method: 'GET', url: '/api/hooey/mortgages/' + plan.id })
      .then(
        (res: any) => {
          this.detail = res.data;
          this.detailLoading = false;
          m.redraw();
        },
        (err: any) => {
          this.notice = apiError(err);
          this.detailLoading = false;
          this.detailId = null;
          m.redraw();
        }
      );
  }

  addTrial(kind: string) {
    const planId = this.detailId;
    if (!planId) return;
    let url = '';
    let body: any = {};
    if (kind === 'early') {
      url = '/api/hooey/mortgages/' + planId + '/early-repays';
      body = { repay_date: this.earlyForm.repay_date, amount: Number(this.earlyForm.amount), mode: this.earlyForm.mode };
    } else if (kind === 'conv') {
      url = '/api/hooey/mortgages/' + planId + '/conversions';
      body = { convert_date: this.convForm.convert_date, amount: Number(this.convForm.amount), gjj_rate: Number(this.convForm.gjj_rate) };
    } else {
      url = '/api/hooey/mortgages/' + planId + '/rate-changes';
      body = { part_key: this.rateForm.part_key, effective_date: this.rateForm.effective_date, new_rate: Number(this.rateForm.new_rate) };
    }
    this.trialBusy = kind;
    this.trialError = null;
    (app as any)
      .request({ method: 'POST', url, body })
      .then(
        () => {
          this.trialBusy = null;
          this.notice = '已添加。';
          // Refresh the open detail and the plan summaries in place.
          (app as any)
            .request({ method: 'GET', url: '/api/hooey/mortgages/' + planId })
            .then(
              (res: any) => {
                this.detail = res.data;
                this.loadPlans();
                m.redraw();
              },
              () => m.redraw()
            );
          m.redraw();
        },
        (err: any) => {
          this.trialBusy = null;
          this.trialError = apiError(err);
          m.redraw();
        }
      );
  }

  deleteTrial(kind: string, rowId: number) {
    const planId = this.detailId;
    if (!planId) return;
    const seg = kind === 'early' ? 'early-repays' : kind === 'conv' ? 'conversions' : 'rate-changes';
    (app as any)
      .request({ method: 'DELETE', url: '/api/hooey/mortgages/' + planId + '/' + seg + '/' + rowId })
      .then(
        () => {
          this.notice = '已删除。';
          this.loadPlans();
          (app as any)
            .request({ method: 'GET', url: '/api/hooey/mortgages/' + planId })
            .then(
              (res: any) => {
                this.detail = res.data;
                m.redraw();
              },
              () => m.redraw()
            );
          m.redraw();
        },
        (err: any) => {
          this.notice = apiError(err);
          m.redraw();
        }
      );
  }

  field(label: string, input: any) {
    return m('div', { style: 'margin-bottom:10px;' }, [m('label', { style: 'display:block; font-size:16px; margin-bottom:4px;' }, label), input]);
  }

  textInput(key: string, attrs: any = {}) {
    return m('input', {
      style: INPUT_STYLE,
      type: attrs.type || 'text',
      step: attrs.step,
      min: attrs.min,
      max: attrs.max,
      placeholder: attrs.placeholder || '',
      value: this.form[key],
      oninput: (e: any) => {
        this.form[key] = e.target.value;
      },
    });
  }

  selectInput(key: string, options: [string, string][], onChange?: (v: string) => void) {
    return m(
      'select',
      {
        style: SELECT_STYLE,
        value: this.form[key],
        onchange: (e: any) => {
          this.form[key] = e.target.value;
          if (onChange) onChange(e.target.value);
        },
      },
      options.map(([v, l]) => m('option', { value: v }, l))
    );
  }

  viewForm() {
    const f = this.form;
    const amounts = formAmounts(f);
    return m('div.HooeyLoan-form', { style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); border-radius:8px; padding:12px; margin-top:10px;' }, [
      m('h4', { style: 'font-size:16px; margin:0 0 10px;' }, this.editingId ? '编辑贷款方案' : '新建贷款方案'),
      this.feed
        ? m('p', { style: 'font-size:14px; color:var(--muted-color); margin:0 0 10px;' }, [
            '参考利率：LPR 5年期 ',
            fmtRate(this.feed.lpr_5y ? this.feed.lpr_5y.rate : null),
            ' · 商贷 ',
            fmtRate(this.feed.sz_commercial ? this.feed.sz_commercial.rate : null),
            ' · 公积金 ',
            fmtRate(this.feed.gjj_over5y ? this.feed.gjj_over5y.rate : null),
          ])
        : null,
      this.field('方案名称', this.textInput('name', { placeholder: '如 首套房贷（不填则为“房贷方案”）' })),
      this.field('贷款方式', this.selectInput('loan_mode', [
        ['commercial', '商贷'],
        ['combined', '组合贷'],
        ['gjj', '纯公积金'],
      ])),
      this.field('购房总价（元，可不填）', this.textInput('total_price', { type: 'number', step: '10000', min: '0' })),
      this.field('贷款总额（元）', this.textInput('loan_total', { type: 'number', step: '10000', min: '1' })),
      f.loan_mode !== 'gjj'
        ? this.field('商贷年利率（%）', this.textInput('commercial_rate', { type: 'number', step: '0.001', min: '0', max: '20' }))
        : null,
      f.loan_mode !== 'commercial'
        ? this.field('公积金年利率（%）', this.textInput('gjj_rate', { type: 'number', step: '0.001', min: '0', max: '20' }))
        : null,
      f.loan_mode === 'combined'
        ? m('div', [
            this.field('公积金贷款额（元，不填默认 70 万封顶）', this.textInput('gjj_amount', { type: 'number', step: '10000', min: '0' })),
            m('p', { style: 'font-size:14px; color:var(--muted-color); margin:0 0 10px;' }, `组合分配：商贷 ${fmtMoney(amounts.commercial)} · 公积金 ${fmtMoney(amounts.gjj)}`),
          ])
        : null,
      this.field('贷款期限（月，最长 684）', this.textInput('term_months', { type: 'number', min: '1', max: '684' })),
      this.field('还款方式', this.selectInput('method', [
        ['equal_installment', '等额本息'],
        ['equal_principal', '等额本金'],
      ])),
      this.field('首次还款日', this.textInput('first_repayment_date', { type: 'date' })),
      this.formError ? m('p', { style: 'color:color-mix(in srgb, #dc2626 60%, var(--text-color)); font-size:16px;' }, this.formError) : null,
      m('div', { style: 'display:flex; flex-wrap:wrap; gap:8px;' }, [
        m('button.Button.Button--primary', { type: 'button', disabled: this.formBusy, onclick: () => this.submitForm() }, this.formBusy ? '保存中…' : '保存方案'),
        m('button.Button', { type: 'button', onclick: () => { this.formOpen = false; } }, '取消'),
      ]),
    ]);
  }

  viewSummary(plan: any) {
    const s = plan.summary;
    if (!s) return null;
    const next = s.next;
    const days = next && next.date ? daysUntil(next.date) : null;
    const totalPrice = Number(plan.total_price || 0);
    const downPayment = totalPrice > 0 ? totalPrice - Number(plan.loan_total || 0) : 0;
    return m('div', { style: 'font-size:16px; line-height:1.7;' }, [
      totalPrice > 0
        ? m('div', `房屋总价 ${fmtMoney(totalPrice)} · 首付 ${fmtMoney(downPayment)}（${((downPayment / totalPrice) * 100).toFixed(2)}%） · 贷款 ${fmtMoney(plan.loan_total)}`)
        : null,
      plan.method === 'equal_principal'
        ? m('div', `首月月供 ${fmtMoney(s.first_payment)}，月递减 ${fmtMoney(s.monthly_decline)}`)
        : m('div', `月供 ${fmtMoney(s.first_payment)}`),
      m('div', `总利息 ${fmtMoney(s.total_interest)} · 贷款还款总额 ${fmtMoney(s.total_payment)}`),
      totalPrice > 0
        ? m('div', `购房总支出（首付+贷款本息） ${fmtMoney(downPayment + Number(s.total_payment || 0))}`)
        : null,
      m('div', `共 ${s.count} 期${s.end_date ? '，至 ' + s.end_date : ''}`),
      next
        ? m('div', { style: days !== null && days <= 7 ? 'color:color-mix(in srgb, #dc2626 60%, var(--text-color)); font-weight:bold;' : '' }, [
            `下次还款：${next.date}（第 ${next.n} 期）${fmtMoney(next.payment)}`,
            days !== null && days <= 7 ? (days === 0 ? ' · 今天到期' : ` · ${days} 天内到期`) : '',
          ])
        : m('div', '暂无未来还款。'),
    ]);
  }

  viewDetail() {
    const d = this.detail;
    if (!d) return null;
    const plan = d.plan;
    const s = d.summary;
    const sched = s.schedule;
    return m('div.HooeyLoan-detail', { style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); border-radius:8px; padding:12px; margin-top:10px;' }, [
      m('h4', { style: 'font-size:16px; margin:0 0 10px;' }, '方案详情'),
      this.viewSummary({ method: plan.method, total_price: plan.total_price, loan_total: plan.loan_total, summary: { ...s, next: s.next } }),
      d.base
        ? m('p', { style: 'font-size:16px; margin:8px 0 0;' }, `相比原计划：省利息 ${fmtMoney(d.base.total_interest - s.total_interest)}（原总利息 ${fmtMoney(d.base.total_interest)}）`)
        : null,
      m('h5', { style: 'font-size:16px; margin:16px 0 8px;' }, '提前还款试算'),
      d.early.length
        ? m('ul', { style: 'list-style:none; padding:0; margin:0 0 10px;' }, d.early.map((e: any) =>
            m('li', { style: 'display:flex; justify-content:space-between; gap:8px; padding:6px 0; border-bottom:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); font-size:16px;' }, [
              m('span', `${e.repay_date} · ${fmtMoney(e.amount)} · ${EARLY_MODE_LABELS[e.mode] || e.mode}`),
              m('button.Button.Button--link', { type: 'button', onclick: () => this.deleteTrial('early', e.id) }, '删除'),
            ])))
        : m('p', { style: 'font-size:16px;' }, '暂无提前还款记录。'),
      m('div', [
        this.field('还款日（未来还款日）', m('select', {
          style: SELECT_STYLE,
          value: this.earlyForm.repay_date,
          onchange: (e: any) => { this.earlyForm.repay_date = e.target.value; },
        }, [
          m('option', { value: '' }, d.future_dates.length ? '请选择还款日' : '请先设置首次还款日'),
          ...d.future_dates.map((dt: string) => m('option', { value: dt }, dt)),
        ])),
        this.field('提前还款金额（元）', m('input', {
          style: INPUT_STYLE, type: 'number', step: '10000', min: '1', value: this.earlyForm.amount,
          oninput: (e: any) => { this.earlyForm.amount = e.target.value; },
        })),
        this.field('提前还款方式', m('select', {
          style: SELECT_STYLE,
          value: this.earlyForm.mode,
          onchange: (e: any) => { this.earlyForm.mode = e.target.value; },
        }, [
          m('option', { value: 'reduce_payment' }, '减少月供'),
          m('option', { value: 'shorten_term' }, '缩短年限'),
        ])),
        m('button.Button.Button--primary', { type: 'button', disabled: this.trialBusy === 'early', onclick: () => this.addTrial('early') }, this.trialBusy === 'early' ? '添加中…' : '添加提前还款'),
      ]),
      d.has_commercial ? m('div', [
        m('h5', { style: 'font-size:16px; margin:16px 0 8px;' }, '商转公试算'),
        d.conversions.length
          ? m('ul', { style: 'list-style:none; padding:0; margin:0 0 10px;' }, d.conversions.map((c: any) =>
              m('li', { style: 'display:flex; justify-content:space-between; gap:8px; padding:6px 0; border-bottom:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); font-size:16px;' }, [
                m('span', `${c.convert_date} · ${fmtMoney(c.amount)} · 公积金利率 ${fmtRate(c.gjj_rate)}`),
                m('button.Button.Button--link', { type: 'button', onclick: () => this.deleteTrial('conv', c.id) }, '删除'),
              ])))
          : m('p', { style: 'font-size:16px;' }, '暂无商转公记录。'),
        this.field('转贷日期（未来还款日）', m('select', {
          style: SELECT_STYLE,
          value: this.convForm.convert_date,
          onchange: (e: any) => { this.convForm.convert_date = e.target.value; },
        }, [
          m('option', { value: '' }, d.future_dates.length ? '请选择转贷日期' : '请先设置首次还款日'),
          ...d.future_dates.map((dt: string) => m('option', { value: dt }, dt)),
        ])),
        this.field('转贷金额（元）', m('input', {
          style: INPUT_STYLE, type: 'number', step: '10000', min: '1', value: this.convForm.amount,
          oninput: (e: any) => { this.convForm.amount = e.target.value; },
        })),
        this.field('转后公积金年利率（%）', m('input', {
          style: INPUT_STYLE, type: 'number', step: '0.001', min: '0', max: '20', value: this.convForm.gjj_rate,
          oninput: (e: any) => { this.convForm.gjj_rate = e.target.value; },
        })),
        m('button.Button.Button--primary', { type: 'button', disabled: this.trialBusy === 'conv', onclick: () => this.addTrial('conv') }, this.trialBusy === 'conv' ? '添加中…' : '添加商转公'),
      ]) : null,
      m('h5', { style: 'font-size:16px; margin:16px 0 8px;' }, '利率历史'),
      d.rate_changes.length
        ? m('ul', { style: 'list-style:none; padding:0; margin:0 0 10px;' }, d.rate_changes.map((r: any) =>
            m('li', { style: 'display:flex; justify-content:space-between; gap:8px; padding:6px 0; border-bottom:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); font-size:16px;' }, [
              m('span', `${r.effective_date} 起 · ${r.part_key === 'commercial' ? '商贷' : '公积金'} → ${fmtRate(r.new_rate)}${r.is_auto ? '（自动）' : ''}`),
              m('button.Button.Button--link', { type: 'button', onclick: () => this.deleteTrial('rate', r.id) }, '删除'),
            ])))
        : m('p', { style: 'font-size:16px;' }, '暂无利率变动记录。'),
      m('div', [
        this.field('部位', m('select', {
          style: SELECT_STYLE,
          value: this.rateForm.part_key,
          onchange: (e: any) => { this.rateForm.part_key = e.target.value; },
        }, [
          ...(d.has_commercial ? [m('option', { value: 'commercial' }, '商贷')] : []),
          ...(d.has_gjj ? [m('option', { value: 'gjj' }, '公积金')] : []),
        ])),
        this.field('生效日期（将吸附到该日期后的首个还款日）', m('input', {
          style: INPUT_STYLE, type: 'date', value: this.rateForm.effective_date,
          oninput: (e: any) => { this.rateForm.effective_date = e.target.value; },
        })),
        this.field('新利率（%）', m('input', {
          style: INPUT_STYLE, type: 'number', step: '0.001', min: '0', max: '20', value: this.rateForm.new_rate,
          oninput: (e: any) => { this.rateForm.new_rate = e.target.value; },
        })),
        m('button.Button.Button--primary', { type: 'button', disabled: this.trialBusy === 'rate', onclick: () => this.addTrial('rate') }, this.trialBusy === 'rate' ? '添加中…' : '添加利率变动'),
      ]),
      this.trialError ? m('p', { style: 'color:color-mix(in srgb, #dc2626 60%, var(--text-color)); font-size:16px;' }, this.trialError) : null,
      sched && sched.periods.length
        ? m('div', [
            m('button.Button', {
              type: 'button',
              style: 'margin-top:16px;',
              onclick: () => { this.showSchedule = !this.showSchedule; },
            }, this.showSchedule ? `收起还款计划表（共 ${sched.count} 期）` : `展开还款计划表（共 ${sched.count} 期）`),
            this.showSchedule
              ? m('div', { style: 'overflow-x:auto; margin-top:8px;' }, [
                  m('table', { style: 'border-collapse:collapse; font-size:14px; white-space:nowrap;' }, [
                    m('thead', m('tr', ['期数', '还款日', '本金', '利息', '月供', '剩余本金'].map((h) =>
                      m('th', { style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); padding:6px 8px; text-align:left;' }, h)))),
                    m('tbody', sched.periods.map((p: any) =>
                      m('tr', [
                        m('td', { style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); padding:6px 8px;' }, p.n + (p.extra ? '（含提前还款 ' + fmtMoney(p.extra) + '）' : '') + (p.rate_changed ? '（利率调整）' : '')),
                        m('td', { style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); padding:6px 8px;' }, p.date || '—'),
                        m('td', { style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); padding:6px 8px;' }, fmtMoney(p.principal)),
                        m('td', { style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); padding:6px 8px;' }, fmtMoney(p.interest)),
                        m('td', { style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); padding:6px 8px;' }, fmtMoney(p.payment)),
                        m('td', { style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); padding:6px 8px;' }, fmtMoney(p.remaining)),
                      ]))),
                  ]),
                ])
              : null,
          ])
        : null,
    ]);
  }

  view() {
    return m('div.HooeyLoan', { style: 'margin-top:10px;' }, [
      m('h3', { style: 'font-size:16px; margin:0 0 8px;' }, '贷款方案'),
      this.loading ? m('p', { style: 'font-size:16px;' }, '加载中…') : null,
      this.error ? m('p', { style: 'color:color-mix(in srgb, #dc2626 60%, var(--text-color)); font-size:16px;' }, this.error) : null,
      this.notice ? m('p', { style: 'font-size:16px; color:color-mix(in srgb, #15803d 60%, var(--text-color));' }, this.notice) : null,
      !this.loading && !this.error
        ? m('div', [
            this.plans.map((plan: any) =>
              m('div.HooeyLoan-plan', { key: plan.id, style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); border-radius:8px; padding:12px; margin-bottom:10px;' }, [
                m('div', { style: 'font-size:16px; font-weight:bold; margin-bottom:6px;' }, [
                  plan.name,
                  m('span', { style: 'font-weight:normal; color:var(--muted-color);' }, ` · ${LOAN_MODE_LABELS[plan.loan_mode] || plan.loan_mode} · ${METHOD_LABELS[plan.method] || plan.method} · ${fmtMoney(plan.loan_total)} · ${plan.term_months} 个月`),
                ]),
                this.viewSummary(plan),
                m('div', { style: 'display:flex; flex-wrap:wrap; gap:8px; margin-top:8px;' }, [
                  m('button.Button', { type: 'button', onclick: () => this.toggleDetail(plan) }, this.detailId === plan.id ? '收起详情' : '详情'),
                  m('button.Button', { type: 'button', onclick: () => this.openEditForm(plan) }, '编辑'),
                  m('button.Button', { type: 'button', onclick: () => this.deletePlan(plan) }, '删除'),
                ]),
                this.detailId === plan.id
                  ? (this.detailLoading ? m('p', { style: 'font-size:16px; margin-top:10px;' }, '加载中…') : this.viewDetail())
                  : null,
              ])
            ),
            this.formOpen ? this.viewForm() : m('button.Button.Button--primary', { type: 'button', onclick: () => this.openNewForm() }, '新增贷款方案'),
          ])
        : null,
    ]);
  }
}

// Card shell matching the election pages: white card inside the
// Flarum .container, so standalone plugin pages are not bare.
const CARD_STYLE: Record<string, string> = {
  border: '1px solid color-mix(in srgb, var(--muted-color) 35%, transparent)',
  borderRadius: '8px',
  padding: '12px',
  marginBottom: '12px',
  backgroundColor: 'var(--body-bg)',
};


// ---- 认证纠错 section (on /my-houses, logged-in only) ----
const CORRECTION_STATUS_LABELS: Record<string, string> = {
  pending: '待审核',
  approved: '已通过',
  rejected: '已驳回',
};

class CorrectionSection extends Component {
  loading: boolean = true;
  items: any[] = [];
  error: string | null = null;
  notice: string | null = null;
  query: string = '';
  results: any[] = [];
  selected: any = null;
  currentId: string = '';
  reason: string = '';
  busy: boolean = false;
  timer: any = null;

  oninit(vnode: any) {
    super.oninit(vnode);
    this.houses = vnode.attrs.houses || [];
    this.load();
  }
  houses: any[] = [];

  load() {
    (app as any)
      .request({ method: 'GET', url: '/api/hooey/my-residence-corrections' })
      .then(
        (res: any) => {
          this.items = res.data || [];
          this.loading = false;
          m.redraw();
        },
        () => {
          this.loading = false;
          m.redraw();
        }
      );
  }

  search(q: string) {
    this.query = q;
    this.selected = null;
    if (this.timer) clearTimeout(this.timer);
    if (q.trim().length < 2) {
      this.results = [];
      return;
    }
    this.timer = setTimeout(() => {
      (app as any)
        .request({ method: 'GET', url: '/api/hooey/residences/search?q=' + encodeURIComponent(q.trim()) })
        .then(
          (res: any) => {
            this.results = res.data || [];
            m.redraw();
          },
          () => {
            this.results = [];
            m.redraw();
          }
        );
    }, 300);
  }

  submit() {
    if (!this.selected) {
      this.error = '请先搜索并选择要纠正到的房屋。';
      return;
    }
    if (this.reason.trim().length < 5) {
      this.error = '请填写纠错原因（至少 5 字）。';
      return;
    }
    this.busy = true;
    this.error = null;
    (app as any)
      .request({
        method: 'POST',
        url: '/api/hooey/residence-corrections',
        body: {
          requested_residence_id: this.selected.id,
          current_residence_id: this.currentId ? parseInt(this.currentId, 10) : null,
          reason: this.reason.trim(),
        },
      })
      .then(
        () => {
          this.busy = false;
          this.notice = '纠错申请已提交，等待管理员审核。';
          this.selected = null;
          this.query = '';
          this.reason = '';
          this.load();
          m.redraw();
        },
        (err: any) => {
          this.busy = false;
          this.error = apiError(err);
          m.redraw();
        }
      );
  }

  view() {
    return m('div.HooeyCorrection', { style: 'margin-top:24px; border-top:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); padding-top:16px;' }, [
      m('h3', { style: 'font-size:16px; margin:0 0 8px;' }, '认证纠错'),
            this.notice ? m('p', { style: 'color:color-mix(in srgb, #15803d 60%, var(--text-color)); font-size:16px;' }, this.notice) : null,
      this.error ? m('p', { style: 'color:color-mix(in srgb, #dc2626 60%, var(--text-color)); font-size:16px;' }, this.error) : null,
      this.houses.length
        ? m('div', { style: 'margin-bottom:10px;' }, [
            m('label', { style: 'display:block; font-size:16px; margin-bottom:4px;' }, '当前认证房屋（可选，审核通过后将移除该认证）'),
            m(
              'select',
              {
                style: SELECT_STYLE,
                value: this.currentId,
                onchange: (e: any) => {
                  this.currentId = e.target.value;
                },
              },
              [
                m('option', { value: '' }, '不移除现有认证'),
                ...this.houses.map((h: any) =>
                  m('option', { value: String(h.id) }, `${h.community}${h.building}${h.unit}${h.room_no}`)
                ),
              ]
            ),
          ])
        : null,
      m('div', { style: 'margin-bottom:10px;' }, [
        m('label', { style: 'display:block; font-size:16px; margin-bottom:4px;' }, '要纠正到的房屋（搜索选择）'),
        m('input', {
          style: INPUT_STYLE,
          type: 'text',
          placeholder: '搜索小区/楼栋/房号，如 41栋、1002',
          value: this.query,
          oninput: (e: any) => this.search(e.target.value),
        }),
        this.selected
          ? m('div', { style: 'margin-top:4px; font-size:16px;' }, '已选：' + this.selected.label)
          : null,
        this.results.length
          ? m(
              'ul',
              { style: 'list-style:none; padding:0; margin:4px 0 0; border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); max-height:200px; overflow:auto;' },
              this.results.map((h: any) =>
                m(
                  'li',
                  {
                    style: 'padding:6px 8px; cursor:pointer; font-size:16px;',
                    onclick: () => {
                      this.selected = { ...h, label: h.label || `${h.community}${h.building}${h.unit}${h.room_no}` };
                      this.query = this.selected.label;
                      this.results = [];
                      m.redraw();
                    },
                  },
                  h.label || `${h.community}${h.building}${h.unit}${h.room_no}`
                )
              )
            )
          : null,
      ]),
      m('div', { style: 'margin-bottom:10px;' }, [
        m('label', { style: 'display:block; font-size:16px; margin-bottom:4px;' }, '纠错原因'),
        m('textarea', {
          style: INPUT_STYLE,
          rows: 3,
          placeholder: '如：注册时选错单元，实际为…',
          value: this.reason,
          oninput: (e: any) => {
            this.reason = e.target.value;
          },
        }),
      ]),
      m(
        'button.Button.Button--primary',
        { type: 'button', disabled: this.busy, onclick: () => this.submit() },
        this.busy ? '提交中…' : '提交纠错申请'
      ),
      this.loading
        ? m('p', { style: 'font-size:16px; margin-top:12px;' }, '加载中…')
        : this.items.length
          ? m('div', { style: 'margin-top:16px;' }, [
              m('h4', { style: 'font-size:16px; margin:0 0 8px;' }, '我的纠错申请'),
              ...this.items.map((c: any) =>
                m('div', { key: c.id, style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); border-radius:8px; padding:10px; margin-bottom:8px; font-size:16px;' }, [
                  m('div', `${c.current_residence ? c.current_residence.label + ' → ' : ''}${c.requested_residence ? c.requested_residence.label : ''} · ${CORRECTION_STATUS_LABELS[c.status] || c.status}`),
                  m('div', { style: 'color:var(--muted-color); font-size:14px;' }, c.reason + (c.review_note ? `（审核备注：${c.review_note}）` : '')),
                ])
              ),
            ])
          : null,
    ]);
  }
}




// ---- 房号异议 section (on /my-houses, same-house certified only) ----
// Display names already show 房号 · 昵称 to logged-in viewers, so
// housemates mutually supervise: this lists the certified accounts of
// the actor's OWN house(s) only (the API takes no house parameter, so
// guests/outsiders can never enumerate another house) and lets a
// housemate report an account as 冒填/填错 with a reason. Admins then
// reject the dispute or revoke that certification (backend 房号异议
// tab); admins + reporter + reported get in-site notifications.
const DISPUTE_STATUS_LABELS: Record<string, string> = {
  pending: '待处理',
  rejected: '已驳回',
  revoked: '已撤销认证',
};

class HouseMembersSection extends Component {
  loading: boolean = true;
  data: any = null;
  error: string | null = null;
  notice: string | null = null;
  reportTarget: any = null; // {residence_id, house_label, member}
  reason: string = '';
  busy: boolean = false;

  oninit(vnode: any) {
    super.oninit(vnode);
    this.load();
  }

  load() {
    (app as any).request({ method: 'GET', url: '/api/hooey/my-house-members' }).then(
      (res: any) => {
        this.data = res.data || null;
        this.loading = false;
        m.redraw();
      },
      () => {
        // Guests / inactive accounts / feature off: render nothing.
        this.data = null;
        this.loading = false;
        m.redraw();
      }
    );
  }

  submitReport() {
    if (!this.reportTarget || this.busy) return;
    if (this.reason.trim().length < 5) {
      this.error = '请填写举报理由（至少 5 字）。';
      return;
    }
    this.busy = true;
    this.error = null;
    (app as any)
      .request({
        method: 'POST',
        url: '/api/hooey/house-disputes',
        body: {
          residence_id: this.reportTarget.residence_id,
          reported_user_id: this.reportTarget.member.user_id,
          reason: this.reason.trim(),
        },
      })
      .then(
        () => {
          this.busy = false;
          this.notice = '房号异议已提交，等待管理员处理。';
          this.reportTarget = null;
          this.reason = '';
          this.load();
          m.redraw();
        },
        (err: any) => {
          this.busy = false;
          this.error = apiError(err);
          m.redraw();
        }
      );
  }

  view() {
    if (this.loading || !this.data || !this.data.enabled || !(this.data.houses || []).length) {
      return null;
    }
    const disputes = this.data.my_disputes || [];
    return m('div.HooeyHouseMembers', { style: 'margin-top:24px; border-top:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); padding-top:16px;' }, [
      m('h3', { style: 'font-size:16px; margin:0 0 8px;' }, '本户账号与房号异议'),
      this.notice ? m('p', { style: 'color:color-mix(in srgb, #15803d 60%, var(--text-color)); font-size:16px;' }, this.notice) : null,
      this.error ? m('p', { style: 'color:color-mix(in srgb, #dc2626 60%, var(--text-color)); font-size:16px;' }, this.error) : null,
      ...this.data.houses.map((h: any) =>
        m('div', { key: h.residence_id, style: 'margin-bottom:16px;' }, [
          m('div', { style: 'font-size:16px; font-weight:bold; margin-bottom:8px;' },
            h.house_label + ' · 本户账号 ' + h.member_count + ' 个'),
          ...(h.members || []).map((member: any) =>
            m('div', {
              key: member.user_id,
              style: 'display:flex; flex-wrap:wrap; gap:8px; align-items:center; border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); border-radius:8px; padding:10px; margin-bottom:8px; font-size:16px;',
            }, [
              m('span', { style: 'font-weight:bold;' }, member.nickname),
              m('span', { style: 'color:var(--muted-color);' },
                (ROLE_LABELS[member.role] || member.role)
                + (member.is_self ? ' · 本人' : '')
                + (member.certified_at ? ' · 认证于 ' + member.certified_at : '')),
              member.is_self
                ? null
                : member.my_pending_dispute_id
                  ? m('span', { style: 'margin-left:auto; color:var(--muted-color);' }, '已举报，待处理')
                  : m('button.Button', {
                      type: 'button',
                      style: 'margin-left:auto; white-space:nowrap;',
                      onclick: () => {
                        this.reportTarget = { residence_id: h.residence_id, house_label: h.house_label, member };
                        this.reason = '';
                        this.error = null;
                        this.notice = null;
                        m.redraw();
                      },
                    }, '举报房号异议'),
            ])
          ),
        ])
      ),
      this.reportTarget
        ? m('div', { style: 'border:1px solid color-mix(in srgb, #dc2626 45%, transparent); border-radius:8px; padding:12px; margin-bottom:16px;' }, [
            m('div', { style: 'font-size:16px; font-weight:bold; margin-bottom:8px;' },
              '举报 ' + this.reportTarget.house_label + ' · ' + this.reportTarget.member.nickname),
            m('label', { style: 'display:block; font-size:16px; margin-bottom:4px;' }, '举报理由（冒填/填错的依据，5-1000 字）'),
            m('textarea', {
              style: INPUT_STYLE,
              rows: 3,
              placeholder: '如：本户没有这个人，疑似冒填本户房号…',
              value: this.reason,
              oninput: (e: any) => { this.reason = e.target.value; },
            }),
            m('p', { style: 'color:var(--muted-color); font-size:14px; margin:6px 0;' },
              '提交后管理员与被举报人会收到站内通知，管理员核实后驳回异议或撤销其本户认证。'),
            m('div', { style: 'display:flex; flex-wrap:wrap; gap:8px;' }, [
              m('button.Button.Button--primary', {
                type: 'button', disabled: this.busy, onclick: () => this.submitReport(),
              }, this.busy ? '提交中…' : '提交房号异议'),
              m('button.Button', {
                type: 'button', disabled: this.busy,
                onclick: () => { this.reportTarget = null; this.reason = ''; m.redraw(); },
              }, '取消'),
            ]),
          ])
        : null,
      disputes.length
        ? m('div', [
            m('h4', { style: 'font-size:16px; margin:0 0 8px;' }, '我提交的房号异议'),
            ...disputes.map((d: any) =>
              m('div', { key: d.id, style: 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); border-radius:8px; padding:10px; margin-bottom:8px; font-size:16px;' }, [
                m('div', (d.house_label || '') + ' · ' + (d.reported_name || '') + ' · ' + (DISPUTE_STATUS_LABELS[d.status] || d.status)),
                m('div', { style: 'color:var(--muted-color); font-size:14px;' },
                  d.reason + (d.review_note ? '（处理备注：' + d.review_note + '）' : '')),
              ])
            ),
          ])
        : null,
    ]);
  }
}

// Owner-generated resident codes on /my-houses. Declaration is part
// of the design: resident-code members have no committee vote.
class ResidentInviteSection extends Component {
  loading: boolean = true;
  data: any = null;
  busy: boolean = false;
  error: string | null = null;
  generated: any = null;
  selectedHouse: string = '';

  oninit(vnode: any) {
    super.oninit(vnode);
    this.load();
  }

  load() {
    (app as any).request({ method: 'GET', url: '/api/hooey/my-invite-codes' }).then(
      (res: any) => {
        this.data = res.data || null;
        if (this.data && this.data.houses && this.data.houses.length && !this.selectedHouse) {
          this.selectedHouse = String(this.data.houses[0].residence_id);
        }
        this.loading = false;
        m.redraw();
      },
      () => { this.loading = false; m.redraw(); }
    );
  }

  generate() {
    if (this.busy || !this.selectedHouse) return;
    this.busy = true;
    this.error = null;
    (app as any).request({
      method: 'POST', url: '/api/hooey/my-invite-codes',
      body: { residence_id: parseInt(this.selectedHouse, 10) },
    }).then(
      (res: any) => {
        this.busy = false;
        this.data = res.data || this.data;
        this.generated = (res.data || {}).generated || null;
        m.redraw();
      },
      (err: any) => {
        this.busy = false;
        this.error = apiError(err);
        m.redraw();
      }
    );
  }

  revoke(id: number) {
    (app as any).request({ method: 'POST', url: '/api/hooey/my-invite-codes/' + id + '/revoke', body: {} }).then(
      (res: any) => { this.data = res.data || this.data; m.redraw(); },
      (err: any) => { this.error = apiError(err); m.redraw(); }
    );
  }

  view() {
    if (this.loading || !this.data || !(this.data.houses || []).length) return null;
    const cap = this.data.cap || 6;
    const statusLabels: Record<string, string> = { unused: '未用', partial: '部分已用', used: '已用', expired: '已过期', revoked: '已作废' };
    return m('div.HooeyResidentInvites', { style: 'margin-top:24px; border-top:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); padding-top:16px;' }, [
      m('h3', { style: 'font-size:16px; margin:0 0 8px;' }, '生成住户邀请链接'),
      m('p', { style: 'font-size:16px; line-height:1.8; margin:0 0 10px;' },
        '住户邀请链接给家人住户注册用，注册后为住户身份，没有业委会投票权。每户最多 ' + cap + ' 个账号（含业主），住户邀请链接只能用一次、' + (this.data.valid_days || 30) + ' 天有效。'),
      this.error ? m('p', { style: 'color:color-mix(in srgb, #dc2626 60%, var(--text-color)); font-size:16px;' }, this.error) : null,
      this.data.houses.length > 1
        ? m('div', { style: 'margin-bottom:10px;' }, [
            m('select', {
              style: SELECT_STYLE, value: this.selectedHouse,
              onchange: (e: any) => { this.selectedHouse = e.target.value; },
            }, this.data.houses.map((h: any) =>
              m('option', { value: String(h.residence_id) },
                h.label + '（已有 ' + h.member_count + ' 个账号' + (h.pending_codes ? '，待用住户邀请链接 ' + h.pending_codes + ' 个' : '') + '）'))),
          ])
        : m('p', { style: 'font-size:16px; margin:0 0 10px; color:var(--muted-color);' },
            this.data.houses[0].label + '：已有 ' + this.data.houses[0].member_count + ' 个账号'
            + (this.data.houses[0].pending_codes ? '，待用住户邀请链接 ' + this.data.houses[0].pending_codes + ' 个' : '')
            + '，还可生成 ' + (this.data.houses[0].remaining === null ? '不限' : this.data.houses[0].remaining + ' 个')),
      m('button.Button.Button--primary', {
        type: 'button', disabled: this.busy, onclick: () => this.generate(),
      }, this.busy ? '生成中…' : '生成住户邀请链接'),
      this.generated
        ? m('div', { style: 'margin-top:12px; border:1px solid color-mix(in srgb, #15803d 55%, transparent); border-radius:8px; padding:12px; font-size:16px;' }, [
            m('div', '住户邀请链接（只显示这一次，请复制发给家人，点开直接注册）：'),
            m('div', { style: 'font-family:monospace; font-size:16px; word-break:break-all; margin:6px 0;' }, inviteLink(this.generated.code)),
            m('button.Button.Button--primary', {
              type: 'button',
              onclick: () => { try { navigator.clipboard.writeText(inviteLink(this.generated.code)); } catch (e) {} },
            }, '复制邀请链接'),
            m('span', { style: 'margin-left:8px; color:var(--muted-color);' }, '有效期至 ' + String(this.generated.expires_at).slice(0, 10)),
          ])
        : null,
      (this.data.codes || []).length
        ? m('div', { style: 'margin-top:16px;' }, [
            m('h4', { style: 'font-size:16px; margin:0 0 8px;' }, '我生成的住户邀请'),
            ...this.data.codes.map((c: any) =>
              m('div', { key: c.id, style: 'display:flex; flex-wrap:wrap; gap:8px; align-items:center; border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); border-radius:8px; padding:10px; margin-bottom:8px; font-size:16px;' }, [
                m('span', { style: 'font-family:monospace;' }, c.code_hint),
                m('span', (c.house_label || '') + ' · ' + (statusLabels[c.status] || c.status)
                  + (c.expires_at ? ' · 至 ' + String(c.expires_at).slice(0, 10) : '')),
                c.status === 'unused'
                  ? m('button.Button', { type: 'button', onclick: () => this.revoke(c.id) }, '作废')
                  : null,
              ])),
          ])
        : null,
    ]);
  }
}


// NOTE: Flarum 2.x DefaultResolver only accepts Component subclasses (or lazy
// imports) as route components. A plain object component is treated as an
// async import, called as a function, and the resulting error silently
// redirects to the homepage. Hence this page is a Component subclass.
class MyHousesPage extends Component {
  loading: boolean = true;
  houses: any[] = [];
  error: string | null = null;
  feed: any = null;

  oninit(vnode: any) {
    super.oninit(vnode);

    // Guests only see the login prompt: no API request here, so no 403
    // global alert is triggered.
    if (!(app as any).session.user) {
      this.error = '请先登录后查看。';
      this.loading = false;
      return;
    }

    (app as any)
      .request({ method: 'GET', url: '/api/hooey/my-residences' })
      .then(
        (res: any) => {
          this.houses = res.data || [];
          this.loading = false;
          m.redraw();
        },
        () => {
          this.error = '请先登录后查看。';
          this.loading = false;
          m.redraw();
        }
      );

    // Reference rates for the loan forms; failure is non-fatal (the
    // forms carry their own editable defaults).
    (app as any)
      .request({ method: 'GET', url: '/api/hooey/mortgage-rates' })
      .then(
        (res: any) => {
          this.feed = res.data || null;
          m.redraw();
        },
        () => {}
      );
  }

  view() {
    if (this.loading) {
      return m('div.container', m('div.HooeyMyHouses', { style: CARD_STYLE }, m('p', '加载中…')));
    }

    if (this.error) {
      return m('div.container', m('div.HooeyMyHouses', { style: CARD_STYLE }, [
        m('h2', '我的房屋'),
        m('p', { style: 'font-size:16px; line-height:1.8;' }, this.error + '登录并完成房屋认证后可见。仅本人可见。'),
      ]));
    }

    if (!this.houses.length) {
      return m('div.container', m('div.HooeyMyHouses', { style: CARD_STYLE }, [
        m('h2', '我的房屋'),
        m(LinkButton, { href: (app as any).route('hooey.mortgage') }, '房贷计算 →'),
        m('p', { style: 'font-size:16px; line-height:1.8;' },
          '你还没有已认证房屋。完成认证后可见房屋信息与贷款方案。仅本人可见。'),
        m(CorrectionSection, { houses: this.houses }),
      ]));
    }

    return m('div.container', m('div.HooeyMyHouses', { style: CARD_STYLE }, [
      m('h2', '我的房屋'),
      m(LinkButton, { href: (app as any).route('hooey.mortgage') }, '房贷计算 →'),
      m(
        'div.HooeyMyHouses-list',
        this.houses.map((h: any) =>
          m('div.HooeyMyHouses-house', { key: h.id, style: 'margin-bottom:24px;' }, [
            houseInfoCard(h),
            !h.status || h.status === 'active'
              ? m(HouseLoanSection, { house: h, feed: this.feed })
              : null,
          ])
        )
      ),
        m(HouseMembersSection),
        m(ResidentInviteSection),
        m(CorrectionSection, { houses: this.houses }),
    ]));
  }
}

// Profile-page "我的房屋" section. It is only ever mounted on the
// owner's own profile page (see withMyHousesSection); the component
// itself also refuses to fetch or render without a session user, and
// /api/hooey/my-residences only ever returns the actor's own houses,
// so a house number can never leak to anyone but its owner.
class MyHousesSection extends Component {
  loading: boolean = true;
  houses: any[] | null = null;

  oninit(vnode: any) {
    super.oninit(vnode);

    if (!(app as any).session.user) {
      this.loading = false;
      return;
    }

    (app as any)
      .request({ method: 'GET', url: '/api/hooey/my-residences' })
      .then(
        (res: any) => {
          this.houses = res.data || [];
          this.loading = false;
          m.redraw();
        },
        () => {
          // On any failure, render nothing: never claim an empty list
          // when the data simply failed to load.
          this.houses = null;
          this.loading = false;
          m.redraw();
        }
      );
  }

  view() {
    if (this.loading) {
      return m('div.HooeyProfileHouses', [m('h3', '我的房屋'), m('p', '加载中…')]);
    }

    if (this.houses === null) {
      return null;
    }

    return m('div.HooeyProfileHouses', [
      m('h3', '我的房屋'),
      this.houses.length
        ? m('ul.HooeyProfileHouses-list', this.houses.map((h: any) => m('li', houseLine(h))))
        : m('p', '暂无已认证房屋。'),
      m('div', [
        m(LinkButton, { href: (app as any).route('hooey.my-houses') }, '查看我的房屋 →'),
        ' ',
        m(LinkButton, { href: (app as any).route('hooey.mortgage') }, '房贷计算 →'),
      ]),
    ]);
  }
}



// 我的身份: current identities + application entry for the four
// elected roles. Applying auto-posts a campaign discussion in the
// committee-prep board; voting/results live on /elections and in
// that discussion. 临时受邀人员 see their access expiry here.
const ROLE_STATUS_LABELS: Record<string, string> = {
  pending: '待审核', voting: '竞选投票中', approved: '已当选', rejected: '未当选', revoked: '已取消', cancelled: '竞选已取消',
};

class MyRolesPage extends Component {
  loading: boolean = true;
  data: any = null;
  error: string | null = null;
  notes: Record<string, string> = {};
  applying: string | null = null;

  oninit(vnode: any) {
    super.oninit(vnode);
    if (!(app as any).session.user) {
      this.error = '请先登录后查看。';
      this.loading = false;
      return;
    }
    this.load();
  }

  load() {
    (app as any).request({ method: 'GET', url: '/api/hooey/my-roles' }).then(
      (res: any) => { this.data = res.data || null; this.loading = false; m.redraw(); },
      () => { this.error = '加载失败，请刷新重试。'; this.loading = false; m.redraw(); }
    );
  }

  apply(role: string) {
    if (this.applying) return;
    this.applying = role;
    this.error = null;
    (app as any).request({
      method: 'POST', url: '/api/hooey/my-roles',
      body: { role, note: (this.notes[role] || '').trim() || null },
    }).then(
      (res: any) => {
        this.data = res.data || this.data;
        this.applying = null;
        const r = ((res.data || {}).roles || []).find((x: any) => x.role === role);
        if (r && r.discussion_id) {
          (app as any).route.set('/d/' + r.discussion_id);
          return;
        }
        m.redraw();
      },
      (err: any) => {
        this.applying = null;
        this.error = (err && err.response && err.response.errors && err.response.errors[0] && err.response.errors[0].detail) || '申请失败。';
        m.redraw();
      }
    );
  }

  view() {
    const card = 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent); border-radius:8px; padding:14px; margin-bottom:12px; background:var(--control-bg);';
    const cfg = (this.data && this.data.election_config) || {};
    return m('div.container', { style: 'max-width:760px; margin:20px auto; padding:0 12px;' }, [
      m('h2', '我的身份'),
      m('div', { style: 'margin:6px 0 12px;' }, [
        m(LinkButton, { href: '/elections' }, '我的选举（投票与结果） →'),
      ]),
      this.error ? m('div.Alert.Alert--error', this.error) : null,
      this.loading
        ? m('p', '加载中…')
        : !this.data
          ? null
          : [
              this.data.guest_access
                ? m('div', { style: card }, [
                    m('strong', '临时受邀人员'),
                    m('div', this.data.guest_access.status === 'active'
                      ? '有效期至 ' + String(this.data.guest_access.expires_at).slice(0, 10)
                      : '已到期或已取消'),
                  ])
                : null,
              !this.data.is_certified_resident
                ? m('p', '楼栋联络员、业委会筹备组、小区志愿者、业委会成员仅认证住户可申请。')
                : m('p', { style: 'color:var(--muted-color);' },
                    '申请后自动在业委会筹备板块发竞选帖，业主投票 ' + (cfg.vote_days || 7) + ' 天；赞成至少 ' + (cfg.min_support || 3) + ' 票' + (cfg.require_majority ? '且赞成多于反对' : '') + '则当选，结果在竞选帖公布。'),
              ...(this.data.roles || []).map((r: any) =>
                m('div', { style: card }, [
                  m('strong', r.label + (r.scope ? '（' + r.scope + '）' : '')),
                  m('div', { style: 'color:var(--muted-color); margin:4px 0;' }, r.description),
                  r.active
                    ? m('div', '当前身份')
                    : r.status === 'voting'
                      ? m('div', [
                          m('div', '竞选投票中 · 赞成 ' + (r.support || 0) + ' · 反对 ' + (r.oppose || 0)
                            + (r.vote_ends_at ? ' · 截止 ' + String(r.vote_ends_at).slice(0, 16) : '')),
                          r.discussion_id
                            ? m('div', { style: 'margin-top:6px;' }, [m(LinkButton, { href: '/d/' + r.discussion_id }, '竞选帖 →')])
                            : null,
                        ])
                      : [
                          r.status ? m('div', (ROLE_STATUS_LABELS[r.status] || r.status) + (r.review_note ? '：' + r.review_note : '')) : null,
                          r.discussion_id
                            ? m('div', { style: 'margin:4px 0;' }, [m(LinkButton, { href: '/d/' + r.discussion_id }, '竞选帖 →')])
                            : null,
                          this.data.is_certified_resident
                            ? m('div', [
                                m('input.FormControl', {
                                  type: 'text', placeholder: '申请说明（选填，将发在竞选帖）',
                                  style: 'width:100%; box-sizing:border-box; margin:6px 0;',
                                  value: this.notes[r.role] || '',
                                  oninput: (e: any) => { this.notes[r.role] = e.target.value; },
                                }),
                                m('button.Button.Button--primary', {
                                  disabled: this.applying === r.role,
                                  onclick: () => this.apply(r.role),
                                }, this.applying === r.role ? '提交中…' : '申请竞选'),
                              ])
                            : null,
                        ],
                ])
              ),
            ],
    ]);
  }
}


const ROLE_NOTIF_LABELS: Record<string, string> = {
  liaison: '楼栋联络员', hoa_prep: '业委会筹备组', volunteer: '小区志愿者', hoa_member: '业委会成员', guest: '临时受邀人员',
};

class ResidenceRoleNotification extends (Notification as any) {
  view(vnode: any) {
    const v: any = super.view(vnode);
    if (v && v.attrs) {
      v.attrs.avatar = m('span.Avatar.SystemNotificationAvatar', {
        title: '系统通知', 'aria-label': '系统通知',
        style: 'background:linear-gradient(135deg,#0e7c86,#0a5c66);color:#fff;',
      }, m('i.fas.fa-bell', { 'aria-hidden': 'true' }));
    }
    return v;
  }
  icon() { return 'fas fa-id-badge'; }
  href() { const c = this.attrs.notification.content() || {}; return c.status === 'voting' && typeof c.note === 'string' && c.note.startsWith('/d/') ? c.note : '/my-roles'; }
  content() {
    const c = this.attrs.notification.content() || {};
    const label = ROLE_NOTIF_LABELS[c.role] || '身份';
    return c.status === 'voting' ? label + '竞选已发布，请投票'
      : c.status === 'approved' ? label + '已当选'
      : c.status === 'rejected' ? label + '未当选'
      : c.status === 'cancelled' ? label + '竞选已取消'
      : c.status === 'revoked' ? label + '已取消'
      : c.status === 'expired' ? '临时受邀已到期'
      : c.status === 'extended' ? '临时受邀已延期'
      : label + '状态更新';
  }
  excerpt() {
    const c = this.attrs.notification.content() || {};
    return c.status === 'voting' && c.applicant_name ? '申请人：' + c.applicant_name : (c.note || '');
  }
}


class HouseDisputeNotification extends (Notification as any) {
  view(vnode: any) {
    const v: any = super.view(vnode);
    if (v && v.attrs) {
      v.attrs.avatar = m('span.Avatar.SystemNotificationAvatar', {
        title: '系统通知', 'aria-label': '系统通知',
        style: 'background:linear-gradient(135deg,#0e7c86,#0a5c66);color:#fff;',
      }, m('i.fas.fa-bell', { 'aria-hidden': 'true' }));
    }
    return v;
  }
  icon() { return 'fas fa-house'; }
  href() { return '/my-houses'; }
  content() {
    const c = this.attrs.notification.content() || {};
    const who = (c.house_label ? c.house_label + ' · ' : '') + (c.reported_name || '');
    return c.status === 'submitted' ? '房号异议：' + who + ' 被举报'
      : c.status === 'rejected' ? '房号异议已驳回：' + who
      : c.status === 'revoked' ? '房号异议已处理，认证已撤销：' + who
      : '房号异议状态更新：' + who;
  }
  excerpt() {
    const c = this.attrs.notification.content() || {};
    return c.review_note || c.reason || '';
  }
}

(app as any).initializers.add('leungking-residences', () => {
  // Guide residents who have not set a nickname yet (random backend
  // username, shown as 新邻居) to set one; once per browser session.
  try {
    const me = (app as any).session && (app as any).session.user;
    if (
      me &&
      /^user_[0-9a-f]{8}$/.test(me.username() || '') &&
      (me.displayName() || '').includes('新邻居') &&
      !sessionStorage.getItem('nickname-guide-shown')
    ) {
      sessionStorage.setItem('nickname-guide-shown', '1');
      (app as any).alerts.show(
        { type: 'info' },
        m('span', [
          '设置昵称',
          m('a', { href: '/settings', style: 'margin-left:8px; font-weight:bold;' }, '去设置昵称'),
        ])
      );
    }
  } catch (e) { /* never break boot */ }

  // Invite link (?invite=CODE, also #invite=CODE): stash the code,
  // strip it from the address bar so resharing the page does not
  // leak it, and pop the sign-up modal for guests. Logged-in users
  // just get the parameter stripped.
  try {
    const params = new URLSearchParams(window.location.search);
    let invite = params.get('invite') || '';
    if (!invite && window.location.hash) {
      invite = new URLSearchParams(window.location.hash.replace(/^#/, '')).get('invite') || '';
    }
    invite = invite.trim();
    if (invite) {
      params.delete('invite');
      const clean =
        window.location.pathname +
        (params.toString() ? '?' + params.toString() : '');
      window.history.replaceState(null, '', clean);
      if (!(app as any).session.user) {
        try { sessionStorage.setItem('hooey-invite-code', invite); } catch (e) {}
        setTimeout(() => {
          try {
            (app as any).modal.show(() =>
              (window as any).flarum.reg.asyncModuleImport('flarum/forum/components/SignUpModal')
            );
          } catch (e) { /* register button still works with the stashed code */ }
        }, 600);
      }
    }
  } catch (e) { /* never break boot */ }

  (app as any).routes['hooey.my-houses'] = {
    path: '/my-houses',
    component: MyHousesPage,
  };
  (app as any).routes['hooey.my-roles'] = {
    path: '/my-roles',
    component: MyRolesPage,
  };
  try {
    (app as any).notificationComponents.residenceRole = ResidenceRoleNotification;
    (app as any).notificationComponents.houseDispute = HouseDisputeNotification;
    extend((NotificationGrid as any).prototype, 'notificationTypes', function (items: any) {
      items.add('residenceRole', {
        name: 'residenceRole',
        icon: 'fas fa-id-badge',
        label: (app as any).translator.trans('leungking-residences.forum.settings.notify_role_label'),
      });
      items.add('houseDispute', {
        name: 'houseDispute',
        icon: 'fas fa-house',
        label: (app as any).translator.trans('leungking-residences.forum.settings.notify_house_dispute_label'),
      });
    });
  } catch (e) { /* best-effort */ }

  // Verified-resident badge: shown next to the author on posts and on
  // the user profile card (both render user.badges()). Boolean only,
  // never a house number, so it is safe to show publicly.
  // Dedupe: the resolved resident group already renders as its group
  // badge (core key `group<id>`), which means the same thing, so only
  // show this badge when that group badge is absent. The group id
  // comes from the forum payload (Extend\Settings serializeToForum,
  // resolved server-side from the setting or the 认证住户 group name);
  // it is never hardcoded here. When unresolved (null), no dedupe.
  // NOTE: use has(), not get(), for the existence check: core
  // ItemList.get() throws on a missing key.
  extend((User as any).prototype, 'badges', function (this: any, badges: any) {
    try {
      const residentGroupId = (app as any).forum
        ? (app as any).forum.attribute('hooeyResidencesResidentGroupId')
        : null;
      const hasGroupBadge =
        residentGroupId && typeof badges.has === 'function'
          ? badges.has('group' + residentGroupId)
          : false;
      if (this.attribute('is_verified_resident') && !hasGroupBadge) {
        badges.add(
          'verified-resident',
          m('li.Badge', { title: '已认证', style: { backgroundColor: '#1565C0' } }, '已认证'),
          10
        );
      }
    } catch (e) {
      // Never break post rendering on a badge failure.
    }
  });

  // Profile-page houses section: only on the owner's own profile page.
  // Everyone else (including admins viewing someone else, and guests)
  // gets the original content untouched — not even an empty hint — so
  // no house number can leak. The section is keyed by the profile
  // user id because Flarum reuses the page instance across profiles;
  // a key change forces a fresh mount (and fresh fetch) per profile.
  const withMyHousesSection = (proto: any) => {
    extend(proto, 'content', function (this: any, original: any) {
      const sessionUser = (app as any).session.user;
      const pageUser = this.user;
      if (!sessionUser || !pageUser || sessionUser.id() !== pageUser.id()) {
        return original;
      }
      const section = m(MyHousesSection, { key: pageUser.id() });
      return original === undefined || original === null ? section : [section, original];
    });
  };

  // /u/:username is PostsUserPage (eagerly bundled, direct import above);
  // the discussions tab is a lazy chunk, patched via onLoad like the
  // sign-up modal below.
  withMyHousesSection((PostsUserPage as any).prototype);
  flarum.reg.onLoad('core', 'forum/components/DiscussionsUserPage', (DiscussionsUserPage: any) => {
    withMyHousesSection(DiscussionsUserPage.prototype);
  });

  // Header user menu: quick links to the two personal forum pages.
  // SessionDropdown only renders for logged-in users, so these items
  // are login-only by construction. They point at forum pages, never
  // at the admin backend.
  extend((SessionDropdown as any).prototype, 'items', function (this: any, items: any) {
    items.add(
      'my-houses',
      m(LinkButton, { icon: 'fas fa-home', href: (app as any).route('hooey.my-houses') }, '我的房屋'),
      90
    );
    items.add(
      'my-roles',
      m(LinkButton, { icon: 'fas fa-id-badge', href: (app as any).route('hooey.my-roles') }, '我的身份'),
      86
    );
    items.add(
      'my-repairs',
      m(LinkButton, { icon: 'fas fa-tools', href: (app as any).route('hooey.repairs') }, '我的维修单'),
      89
    );
  });

  // Role-election vote widget inside the campaign discussion:
  // support/oppose, one vote per certified resident, changeable
  // until the deadline. The API returns nothing for guests and
  // non-residents, so no widget (and no counts) leak to them.
  try {
    let widgetDiscussionId: string | null = null;
    const renderVoteWidget = (data: any) => {
      const firstPost = document.querySelector('.PostStream .PostStream-item .Post') || document.querySelector('.PostStream-item');
      if (!firstPost) return false;
      let box = document.getElementById('hooey-role-vote') as HTMLElement | null;
      if (!box) {
        box = document.createElement('div');
        box.id = 'hooey-role-vote';
        box.style.cssText = 'border:1px solid color-mix(in srgb, var(--muted-color) 35%, transparent);border-radius:8px;padding:12px;margin:12px 0;background:var(--control-bg);';
        const body = firstPost.querySelector('.Post-body');
        if (body && body.parentNode) body.parentNode.insertBefore(box, body.nextSibling);
        else firstPost.appendChild(box);
      }
      const esc = (t: any) => String(t ?? '').replace(/[&<>"']/g, (c: string) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' } as any)[c]);
      const statusText = data.status === 'voting'
        ? '投票中 · 截止 ' + String(data.vote_ends_at || '').slice(0, 16)
        : data.status === 'approved' ? '已公布：当选'
        : data.status === 'rejected' ? '已公布：未当选'
        : data.status === 'cancelled' ? '竞选已取消' : data.status;
      box.innerHTML =
        '<strong>' + esc(data.role_label) + '竞选投票</strong>' +
        '<div style="color:var(--muted-color);margin:4px 0;">' + esc(statusText) + ' · 赞成至少 ' + esc(data.config?.min_support ?? 3) + ' 票' + (data.config?.require_majority ? '且赞成多于反对' : '') + '</div>' +
        '<div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:8px;">' +
        '<button type="button" class="Button' + (data.my_vote === 'support' ? ' Button--primary' : '') + '" data-choice="support"' + (data.can_vote ? '' : ' disabled') + '>支持（' + data.support + '）</button>' +
        '<button type="button" class="Button' + (data.my_vote === 'oppose' ? ' Button--primary' : '') + '" data-choice="oppose"' + (data.can_vote ? '' : ' disabled') + '>反对（' + data.oppose + '）</button>' +
        '</div>' +
        (data.is_candidate ? '<div style="color:var(--muted-color);margin-top:6px;">申请人不能给自己投票。</div>' : '') +
        (data.my_vote ? '<div style="color:var(--muted-color);margin-top:6px;">你已投' + (data.my_vote === 'support' ? '支持' : '反对') + '，截止前可改票。</div>' : '') +
        '<div id="hooey-role-vote-error" style="color:#dc2626;margin-top:6px;"></div>';
      box.querySelectorAll('button[data-choice]').forEach((btn: any) => {
        btn.onclick = () => {
          btn.disabled = true;
          (app as any).request({
            method: 'POST', url: '/api/hooey/role-votes',
            body: { application_id: data.application_id, choice: btn.dataset.choice },
            errorHandler: () => {},
          }).then(
            (res: any) => { if (res.data) renderVoteWidget(res.data); },
            (err: any) => {
              const el = document.getElementById('hooey-role-vote-error');
              if (el) el.textContent = (err && err.response && err.response.errors && err.response.errors[0] && err.response.errors[0].detail) || '投票失败。';
              btn.disabled = false;
            }
          );
        };
      });
      return true;
    };
    const checkVoteWidget = () => {
      const match = window.location.pathname.match(/^\/d\/(\d+)/);
      if (!match) { widgetDiscussionId = null; return; }
      if (widgetDiscussionId === match[1] && document.getElementById('hooey-role-vote')) return;
      if (!(app as any).session.user) return;
      widgetDiscussionId = match[1];
      (app as any).request({
        method: 'GET', url: '/api/hooey/role-votes?discussion_id=' + match[1],
        errorHandler: () => {},
      }).then(
        (res: any) => {
          if (!res.data) return;
          let tries = 0;
          const timer = setInterval(() => {
            tries++;
            if (renderVoteWidget(res.data) || tries > 20) clearInterval(timer);
          }, 300);
        },
        () => {}
      );
    };
    setInterval(checkVoteWidget, 800);
    checkVoteWidget();
  } catch (e) { /* never break discussion rendering */ }

  // Sign-up modal: invite code + residence fields (backend validation is
  // mandatory; these fields only make the form usable).
  //
  // NOTE (banner fix): SignUpModal is a lazily chunked core component. At
  // boot time flarum.reg.get('core', 'forum/components/SignUpModal') returns
  // undefined until its chunk loads, so touching .prototype synchronously
  // here throws ("Cannot read properties of undefined") and Flarum shows the
  // red "initialization failed" banner. Patch via reg.onLoad instead: the
  // handler runs as soon as the module registers (immediately if it is
  // already loaded, before the modal first renders otherwise).
  const patchSignUpModal = (SignUpModal: any) => {
    const proto: any = SignUpModal.prototype;
    const origFields = proto.fields;
    const origSubmitData = proto.submitData;

    const lookupInvite = (modal: any) => {
      const code = (modal.inviteCode || '').trim();
      modal.inviteState = null;
      if (code.length < 6) {
        modal.boundHouse = null;
        m.redraw();
        return;
      }
      (app as any)
        .request({ method: 'POST', url: '/api/hooey/invite/lookup', body: { invite_code: code } })
        .then(
          (res: any) => {
            const data = res.data || {};
            if ((modal.inviteCode || '').trim() !== code) return;
            modal.inviteType = data.type || null;
            if (data.valid && data.residence) {
              modal.boundHouse = data.residence;
              modal.residenceId = data.residence.id;
              modal.residenceLabel = data.residence.label;
              modal.inviteState = 'bound';
            } else if (data.valid) {
              modal.boundHouse = null;
              modal.inviteState = data.requires_residence ? 'search' : 'no-house';
            } else {
              modal.boundHouse = null;
              modal.inviteState = 'invalid';
            }
            m.redraw();
          },
          () => {
            modal.inviteState = null;
            m.redraw();
          }
        );
    };

    proto.fields = function (this: any) {
      const items = origFields.call(this);
      // Usernames are random backend identifiers and nicknames are
      // set after registration: neither field belongs on sign-up.
      // (Do not rely on extension patch order to remove them.)
      try { items.remove('username'); } catch (e) {}
      try { items.remove('nickname'); } catch (e) {}

      // Invite code comes from the invite link in the background;
      // no invite field is shown on the sign-up form.
      if (!this.inviteCode) {
        const pending = pendingInviteCode();
        if (pending) {
          this.inviteCode = pending;
          setTimeout(() => lookupInvite(this), 0);
        }
      }
      if (this.inviteCode && this.inviteState === 'invalid') {
        items.add(
          'hooey-invite',
          m('div.Form-group', [m('div.HooeyFieldNote', '邀请链接已失效，请联系发链接的人重新发。')]),
          15
        );
      }

      if (this.boundHouse && this.inviteType !== 'merchant' && this.inviteType !== 'official') {
        const h = this.boundHouse;
        items.add(
          'hooey-residence',
          m('div.Form-group', [
            m('label.label', '你的房屋'),
            m('div.HooeyBoundHouse', [
              m('i.icon.fas.fa-house.HooeyBoundHouse-icon'),
              m('div', [
                m('div.HooeyBoundHouse-label', `${h.building}${h.unit} · ${h.room_no}`),
                m('div.HooeyBoundHouse-note', '已按邀请链接自动填好'),
              ]),
            ]),
          ]),
          14
        );
      } else if (this.inviteState === 'search') {
        items.add(
          'hooey-residence',
          m('div.Form-group', [
            m('label.label', '你的房号'),
            m('input.FormControl', {
              name: 'residence_search',
              type: 'text',
              placeholder: '输入房号搜索，如 xxxx',
              'aria-label': '搜索房屋',
              autocomplete: 'off',
              disabled: this.loading,
              value: this.residenceQuery || '',
              oninput: (e: any) => {
                this.residenceQuery = e.target.value;
                this.residenceId = null;
                this.residenceLabel = null;
                const q = (this.residenceQuery || '').trim();
                if (this.residenceSearchTimer) clearTimeout(this.residenceSearchTimer);
                if (q.length < 2) {
                  this.residenceResults = null;
                  m.redraw();
                  return;
                }
                this.residenceSearchTimer = setTimeout(() => {
                  (app as any)
                    .request({ method: 'GET', url: '/api/hooey/residences/search?q=' + encodeURIComponent(q) })
                    .then(
                      (res: any) => {
                        this.residenceResults = res.data || [];
                        m.redraw();
                      },
                      () => {
                        this.residenceResults = [];
                        m.redraw();
                      }
                    );
                }, 300);
              },
            }),
            this.residenceLabel
              ? m('div.HooeyBoundHouse', [
                  m('i.icon.fas.fa-house.HooeyBoundHouse-icon'),
                  m('div', [
                    m('div.HooeyBoundHouse-label', this.residenceLabel),
                    m('div.HooeyBoundHouse-note', '登录后显示房号 + 昵称，请填本人房号'),
                  ]),
                ])
              : null,
            this.residenceResults
              ? m(
                  'div.HooeyHousePicker',
                  this.residenceResults.length
                    ? this.residenceResults.map((h: any) =>
                        m(
                          'button.HooeyHousePicker-item',
                          {
                            type: 'button',
                            className: this.residenceId === h.id ? 'is-selected' : '',
                            onclick: () => {
                              this.residenceId = h.id;
                              this.residenceLabel = `${h.building}${h.unit} · ${h.room_no}`;
                              this.residenceQuery = `${h.building}${h.unit}${h.room_no}`;
                              this.residenceResults = null;
                              m.redraw();
                            },
                          },
                          [
                            m('span.HooeyHousePicker-room', h.room_no),
                            m('span.HooeyHousePicker-where', `${h.building} ${h.unit}`),
                            m('i.icon.fas.fa-check.HooeyHousePicker-check'),
                          ]
                        )
                      )
                    : m('div.HooeyHousePicker-empty', '没找到这个房号，检查一下楼栋和单元')
                )
              : null,
          ]),
          14
        );
      }

      return items;
    };

    proto.submitData = function (this: any) {
      const data = origSubmitData.call(this);
      delete data.username;
      delete data.nickname;
      if (this.inviteCode) data.invite_code = this.inviteCode;
      if (this.residenceId) data.residence_id = this.residenceId;
      return data;
    };
  };

  flarum.reg.onLoad('core', 'forum/components/SignUpModal', patchSignUpModal);

  // House-number login (user design 2026-12-23): one account box.
  // Type a room number (xxxx) or a full house address and the
  // associated houses + nicknames appear below to pick from; then
  // enter the password. Username/email login is untouched. The
  // pick is resolved server-side (password checked against that
  // house's members) and the normal core login runs with the
  // matched username, so session/nickname behaviour is core's.
  const housePattern = /^\s*[一-鿿]*\s*\d{1,3}\s*(栋\s*[一二两三四五六七八九十\d]{1,3}\s*单元|[-_\/]\d{1,2}[-_\/])\s*\d{3,5}\s*号?\s*$/;
  const roomPattern = /^\d{3,5}$/;
  const patchLogInModal = (LogInModal: any) => {
    const proto: any = LogInModal.prototype;
    const origOnsubmit = proto.onsubmit;
    const origFields = proto.fields;

    // Candidates are keyed to the exact identification they were
    // fetched for (houseFor). Core's input uses bidi binding, which
    // replaces any oninput we attach, so state is driven from
    // fields() renders instead: whenever the typed value changes,
    // the old pick/candidates are dropped immediately and a fresh
    // lookup is scheduled. A candidate whose room number does not
    // exactly match the typed room is never shown or auto-picked.
    const exactCandidates = (identification: string, list: any[]) => {
      const room = roomPattern.test(identification)
        ? identification
        : (identification.match(/(\d{3,5})\s*号?\s*$/) || [])[1];
      if (!room) return [];
      return (list || []).filter((c: any) => String(c.room_no) === room);
    };

    const lookupCandidates = (modal: any) => {
      const identification = (modal.identification() || '').trim();
      if (!roomPattern.test(identification) && !housePattern.test(identification)) return;
      modal.houseCache = modal.houseCache || {};
      if (modal.houseCache[identification]) {
        modal.houseFor = identification;
        modal.houseCandidates = exactCandidates(identification, modal.houseCache[identification]);
        modal.housePick = modal.houseCandidates.length === 1 ? modal.houseCandidates[0] : null;
        m.redraw();
        return;
      }
      if (modal.houseFetching === identification) return;
      modal.houseFetching = identification;
      setTimeout(() => {
        if (modal.houseFetching === identification && modal.houseFor !== identification) {
          modal.houseFetching = null;
          modal.houseFor = identification;
          modal.houseCandidates = [];
          modal.housePick = null;
          m.redraw();
        }
      }, 4000);
      (app as any)
        .request({
          method: 'POST',
          url: '/api/hooey/house-candidates',
          body: { identification },
          errorHandler: () => {},
        })
        .then(
          (res: any) => {
            modal.houseCache[identification] = res.data || [];
            if (modal.houseFetching === identification) modal.houseFetching = null;
            if ((modal.identification() || '').trim() !== identification) return;
            modal.houseFor = identification;
            modal.houseCandidates = exactCandidates(identification, res.data || []);
            modal.housePick = modal.houseCandidates.length === 1 ? modal.houseCandidates[0] : null;
            m.redraw();
          },
          () => {
            if (modal.houseFetching === identification) modal.houseFetching = null;
            if ((modal.identification() || '').trim() !== identification) return;
            modal.houseFor = identification;
            modal.houseCandidates = [];
            modal.housePick = null;
            m.redraw();
          }
        );
    };

    proto.fields = function (this: any) {
      const items = origFields.call(this);
      const item = items.get('identification');
      const input = item && item.children && item.children[0];
      if (input && input.attrs) {
        input.attrs.placeholder = '昵称 / 邮箱 / 房号';
        input.attrs['aria-label'] = '昵称、邮箱或房号';
      }

      const identification = (this.identification() || '').trim();
      const isHouse = roomPattern.test(identification) || housePattern.test(identification);

      if (this.houseSeen !== identification) {
        this.houseSeen = identification;
        this.housePick = null;
        this.houseCandidates = null;
        this.houseFor = null;
        if (this.houseTimer) clearTimeout(this.houseTimer);
        if (isHouse) {
          const modal = this;
          this.houseTimer = setTimeout(() => lookupCandidates(modal), 60);
        }
      }

      if (isHouse) {
        const ready = this.houseFor === identification && Array.isArray(this.houseCandidates);
        const list = ready ? exactCandidates(identification, this.houseCandidates) : [];
        items.add(
          'hooey-house-candidates',
          m('div.Form-group', [
            m('label.label', '选择你的房屋和昵称'),
            !ready
              ? m('div.HooeyFieldNote', '正在查找这个房号关联的房屋…')
              : list.length
                ? m(
                    'div.HooeyHousePicker',
                    list.map((c: any) => {
                      const picked =
                        this.housePick &&
                        this.housePick.building === c.building &&
                        this.housePick.unit === c.unit &&
                        this.housePick.room_no === c.room_no &&
                        this.housePick.nickname === c.nickname;
                      return m(
                        'button.HooeyHousePicker-item',
                        {
                          type: 'button',
                          className: picked ? 'is-selected' : '',
                          onclick: () => {
                            this.housePick = c;
                            m.redraw();
                          },
                        },
                        [
                          m('span.HooeyHousePicker-room', `${c.building}${c.unit}${c.room_no}`),
                          m('span.HooeyHousePicker-where', c.nickname),
                          m('i.icon.fas.fa-check.HooeyHousePicker-check'),
                        ]
                      );
                    })
                  )
                : m('div.HooeyFieldNote', '这个房号还没有认证账号，请用昵称或邮箱登录，或先注册认证。'),
          ]),
          25
        );
      }
      return items;
    };

    proto.onsubmit = function (this: any, e: any) {
      const identification = (this.identification() || '').trim();
      // A pick is only valid for the exact identification it was
      // fetched for; anything else is treated as no pick.
      const pick =
        this.houseFor === identification && this.housePick && exactCandidates(identification, [this.housePick]).length
          ? this.housePick
          : null;
      if (!pick && !housePattern.test(identification)) {
        if (roomPattern.test(identification)) {
          e.preventDefault();
          (app as any).alerts.show({ type: 'error' }, '请先在下方选择你的房屋和昵称。');
          return;
        }
        if (identification.includes('@')) {
          return origOnsubmit.call(this, e);
        }
        // Nickname login: usernames are random backend identifiers,
        // so resolve nickname + password to the account first, then
        // run the normal core login. On failure fall through to the
        // core login with the original input (admin username etc.).
        e.preventDefault();
        this.loading = true;
        m.redraw();
        (app as any)
          .request({
            method: 'POST',
            url: '/api/hooey/nickname-login',
            body: { nickname: identification, password: this.password() },
            errorHandler: () => {},
          })
          .then(
            (res: any) => {
              const username = res && res.data && res.data.username;
              if (!username) throw new Error('nickname-login failed');
              this.identification(username);
              this.loading = false;
              origOnsubmit.call(this, e);
            },
            () => {
              this.loading = false;
              origOnsubmit.call(this, e);
            }
          );
        return;
      }
      e.preventDefault();
      this.loading = true;
      m.redraw();
      (app as any)
        .request({
          method: 'POST',
          url: '/api/hooey/house-login',
          body: {
            identification: pick ? `${pick.building}${pick.unit}${pick.room_no}` : identification,
            nickname: pick ? pick.nickname : '',
            password: this.password(),
          },
          errorHandler: () => {},
        })
        .then(
          (res: any) => {
            const username = res && res.data && res.data.username;
            if (!username) throw new Error('house-login failed');
            this.identification(username);
            this.loading = false;
            origOnsubmit.call(this, e);
          },
          () => {
            this.loading = false;
            this.password('');
            (app as any).alerts.show({ type: 'error' }, '房屋号或密码不正确。');
            m.redraw();
          }
        );
    };
  };

  flarum.reg.onLoad('core', 'forum/components/LogInModal', patchLogInModal);
});
