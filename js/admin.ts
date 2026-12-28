import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import m from 'mithril';

const TYPE_LABELS: Record<string, string> = {
  owner: '业主邀请链接',
  resident: '住户邀请链接',
  merchant: '商家邀请链接',
  official: '公务邀请链接',
  guest: '限时邀请链接',
};
const STATUS_LABELS: Record<string, string> = {
  unused: '未用',
  partial: '部分已用',
  used: '已用完',
  expired: '过期',
  revoked: '已作废',
};
function inviteLink(code: string): string {
  return window.location.origin + '/?invite=' + encodeURIComponent(code);
}

const CORRECTION_STATUS_LABELS: Record<string, string> = {
  pending: '待审核',
  approved: '已通过',
  rejected: '已驳回',
};
const DISPUTE_STATUS_LABELS: Record<string, string> = {
  pending: '待处理',
  rejected: '已驳回异议',
  revoked: '已撤销认证',
};
const MEMBER_ROLE_LABELS: Record<string, string> = {
  owner: '业主', family: '家属', tenant: '租户',
};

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

function errDetail(err: any, fallback: string): string {
  return (err && err.response && err.response.errors && err.response.errors[0] && err.response.errors[0].detail) || fallback;
}
const REASON_LABELS: Record<string, string> = {
  grant: '授权',
  'policy-allow': '规则允许',
  'policy-deny': '补丁禁投',
  'no-grant': '无授权',
  'not-allowed': '不在允许名单',
  'supplementary-role': '附加身份，不影响资格（资格看基础身份）',
};

function req(method: string, url: string, body?: any) {
  return (app as any).request({ method, url, body });
}

function inputRow(label: string, value: any, oninput: (v: string) => void, placeholder?: string) {
  return m('div.Form-group', [
    m('label', { style: { display: 'block', marginBottom: '4px' } }, label),
    m('input.FormControl', {
      type: 'text',
      style: { width: '100%', boxSizing: 'border-box' },
      value: value === null || value === undefined ? '' : String(value),
      placeholder: placeholder || '',
      oninput: (e: any) => oninput(e.target.value),
    }),
  ]);
}

// ---- mobile-first presentation helpers (presentation only) ----
// Narrow screens (~390px) cannot fit wide tables: headers split
// character by character and buttons tangle. Lists therefore render as
// cards: one card per row, labeled fields, buttons in a wrapping group.
// Cards are full-width and readable on desktop too.
const cardStyle = {
  border: '1px solid #ddd',
  borderRadius: '6px',
  padding: '12px',
  marginBottom: '10px',
};
const fieldLabelStyle = { color: '#666', fontSize: '13px', marginBottom: '2px' };
const btnRowStyle = { display: 'flex', flexWrap: 'wrap', gap: '6px', marginTop: '8px' };
const noWrapBtn = { whiteSpace: 'nowrap' };

// Admin dropdown restyle (presentation only): the selects previously
// only set width/box-sizing, so their text inherited a pale color on
// the tinted background while text inputs rendered dark — on phones
// the select values looked washed out. Every select now gets an
// explicit dark color, white background, clear border, and a native
// appearance so mobile browsers show the system picker (with its own
// chevron); option text is dark too. Values, options, and behavior
// are untouched.
const SELECT_STYLE = {
  width: '100%',
  boxSizing: 'border-box',
  color: '#111827',
  backgroundColor: '#ffffff',
  border: '1px solid #cbd5e1',
  borderRadius: '6px',
  height: '48px',
  padding: '0 36px 0 12px',
  fontSize: '16px',
  lineHeight: 'normal',
  appearance: 'none',
  WebkitAppearance: 'none',
  backgroundImage: `url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' fill='none' stroke='%23111827' stroke-width='2'/%3E%3C/svg%3E")`,
  backgroundRepeat: 'no-repeat',
  backgroundPosition: 'right 12px center',
  backgroundSize: '12px 8px',
};
const OPTION_STYLE = { color: '#111827', backgroundColor: '#ffffff' };

function fieldLine(label: string, content: any) {
  return m('div', { style: { marginBottom: '6px' } }, [
    m('div', { style: fieldLabelStyle }, label),
    m('div', content),
  ]);
}

function pager(total: number, page: number, hasMore: boolean, prev: () => void, next: () => void, perPage: number = 50) {
  const totalPages = Math.max(1, Math.ceil(total / perPage));
  return m('div', { style: 'margin-top:12px;' }, [
    m('div', `共 ${total} 条，第 ${page} / ${totalPages} 页`),
    m('div', { style: btnRowStyle }, [
      m('button.Button', { style: noWrapBtn, disabled: page <= 1, onclick: prev }, '上一页'),
      m('button.Button', { style: noWrapBtn, disabled: !hasMore, onclick: next }, '下一页'),
    ]),
  ]);
}

class ResidencesAdminPage extends ExtensionPage {
  tab: string = 'houses';

  houses: any[] = [];
  housesMeta: any = null;
  housesQ: string = '';
  housesPage: number = 1;
  housesLoading: boolean = false;
  housesError: string | null = null;
  houseSaving: boolean = false;
  showHouseForm: boolean = false;
  houseForm: any = null;
  bindHouseId: number | null = null;
  bindUsername: string = '';
  bindResults: any[] = [];
  bindOverrideCap: boolean = false;
  bindRole: string = 'owner';
  moveUser: any = null;
  moveFromHouseId: number | null = null;
  moveHouseQuery: string = '';
  moveHouseResults: any[] = [];
  moveHouse: any = null;
  moveRole: string = 'owner';
  moveTimer: any = null;

  invites: any[] = [];
  invitesMeta: any = null;
  invitesLoading: boolean = false;
  invitesGenerating: boolean = false;
  invitesType: string = '';
  invitesStatus: string = '';
  invitesPage: number = 1;
  invitesError: string | null = null;
  genType: string = 'owner';
  genCount: number = 10;
  genMaxUses: number = 1;
  genDays: string = '';
  genAccessDays: number = 30;
  genBatch: string = '';
  genHouseQuery: string = '';
  genHouseResults: any[] = [];
  genHouse: any = null;
  genHouseTimer: any = null;
  generatedCodes: any[] = [];

  corrections: any[] = [];
  correctionsMeta: any = null;
  correctionsStatus: string = 'pending';
  correctionsLoading: boolean = false;
  correctionsError: string | null = null;
  correctionOverride: boolean = false;

  disputes: any[] = [];
  disputesMeta: any = null;
  disputesStatus: string = 'pending';
  disputesLoading: boolean = false;
  disputesError: string | null = null;
  disputeNote: string = '';

  groups: any[] = [];
  settings: any = null;
  settingsError: string | null = null;

  eligibility: any = null;
  eligibilityError: string | null = null;

  oninit(vnode: any) {
    super.oninit(vnode);
    this.loadHouses();
    this.loadSettings();
  }

  // ---------------- houses ----------------

  loadHouses() {
    this.housesLoading = true;
    this.housesError = null;
    const params = [`page=${this.housesPage}`, 'per_page=50'];
    if (this.housesQ.trim()) params.push(`q=${encodeURIComponent(this.housesQ.trim())}`);
    req('GET', '/api/hooey/admin/residences?' + params.join('&')).then(
      (res: any) => {
        this.houses = res.data || [];
        this.housesMeta = res.meta || null;
        this.housesLoading = false;
        m.redraw();
      },
      () => {
        this.housesError = '加载失败，请刷新重试。';
        this.housesLoading = false;
        m.redraw();
      }
    );
  }

  newHouseForm() {
    return {
      id: null, community: '', building: '', unit: '', room_no: '',
      layout_name: '', forecast_area: '', inner_area: '', shared_area: '',
      unit_price: '', sale_total_price: '', remark: '',
    };
  }

  saveHouse() {
    const f = this.houseForm;
    if (!f || !f.community.trim() || !f.building.trim() || !f.unit.trim() || !f.room_no.trim()) {
      this.housesError = '小区、楼栋、单元、房号均为必填。';
      return;
    }
    if (this.houseSaving) return;
    this.houseSaving = true;
    const body: any = { ...f };
    delete body.id;
    const call = f.id
      ? req('PATCH', '/api/hooey/admin/residences/' + f.id, body)
      : req('POST', '/api/hooey/admin/residences', body);
    call.then(
      () => {
        this.houseSaving = false;
        this.showHouseForm = false;
        this.houseForm = null;
        this.housesError = null;
        this.loadHouses();
      },
      (err: any) => {
        this.houseSaving = false;
        this.housesError = (err && err.response && err.response.errors && err.response.errors[0] && err.response.errors[0].detail) || '保存失败。';
        m.redraw();
      }
    );
  }

  async deleteHouse(id: number) {
    if (!(await confirmAction('确定删除这套房屋吗？（已有认证/邀请/纠错记录的房屋无法删除。）'))) return;
    req('DELETE', '/api/hooey/admin/residences/' + id).then(
      () => this.loadHouses(),
      (err: any) => {
        this.housesError = (err && err.response && err.response.errors && err.response.errors[0] && err.response.errors[0].detail) || '删除失败。';
        m.redraw();
      }
    );
  }

  searchBindUsers() {
    const q = this.bindUsername.trim();
    if (q.length < 1) {
      this.bindResults = [];
      return;
    }
    req('GET', '/api/users?filter[q]=' + encodeURIComponent(q) + '&page[limit]=10').then(
      (res: any) => {
        this.bindResults = (res.data || []).map((u: any) => ({
          id: u.id,
          username: u.attributes ? (u.attributes.username || u.attributes.displayName) : u.id,
        }));
        m.redraw();
      },
      () => {
        this.bindResults = [];
        m.redraw();
      }
    );
  }

  bindUser(houseId: number, userId: number) {
    req('POST', '/api/hooey/admin/residences/' + houseId + '/bind', {
      user_id: userId,
      role: this.bindRole,
      override_cap: this.bindOverrideCap,
    }).then(
      () => {
        this.bindHouseId = null;
        this.bindUsername = '';
        this.bindResults = [];
        this.bindOverrideCap = false;
        this.loadHouses();
      },
      (err: any) => {
        this.housesError = errDetail(err, '绑定失败。');
        m.redraw();
      }
    );
  }

  async unbindUser(houseId: number, userId: number, username: string) {
    if (!(await confirmAction(`确定解绑 ${username} 与这套房的认证吗？（邀请链接兑换记录会保留，邀请链接次数不会恢复。）`))) return;
    req('DELETE', '/api/hooey/admin/residences/' + houseId + '/bind/' + userId).then(
      () => this.loadHouses(),
      () => {
        this.housesError = '解绑失败。';
        m.redraw();
      }
    );
  }

  searchMoveHouses(q: string) {
    this.moveHouseQuery = q;
    this.moveHouse = null;
    if (this.moveTimer) clearTimeout(this.moveTimer);
    if (q.trim().length < 2) { this.moveHouseResults = []; return; }
    this.moveTimer = setTimeout(() => {
      req('GET', '/api/hooey/residences/search?q=' + encodeURIComponent(q.trim())).then(
        (res: any) => { this.moveHouseResults = res.data || []; m.redraw(); },
        () => { this.moveHouseResults = []; m.redraw(); }
      );
    }, 300);
  }

  submitMove() {
    if (!this.moveUser || !this.moveHouse) { this.housesError = '请搜索并选择正确的房号。'; return; }
    req('POST', '/api/hooey/admin/memberships/move', {
      user_id: this.moveUser.id,
      from_residence_id: this.moveFromHouseId,
      to_residence_id: this.moveHouse.id,
      role: this.moveRole,
      override_cap: this.bindOverrideCap,
    }).then(
      () => {
        this.moveUser = null; this.moveFromHouseId = null; this.moveHouse = null;
        this.moveHouseQuery = ''; this.housesError = null; this.loadHouses();
      },
      (err: any) => { this.housesError = errDetail(err, '改房号失败。'); m.redraw(); }
    );
  }

  housesPane() {
    const total = this.housesMeta ? this.housesMeta.total : this.houses.length;
    return m('div', [
      m('h3', this.housesMeta ? `房屋管理（共 ${total} 套，可搜索增删改）` : '房屋管理'),
      m('div.Form-group', [
        m('input.FormControl', {
          type: 'text',
          style: { width: '100%', boxSizing: 'border-box' },
          value: this.housesQ,
          placeholder: '搜索小区 / 楼栋 / 单元 / 房号',
          oninput: (e: any) => { this.housesQ = e.target.value; },
        }),
        m('div', { style: btnRowStyle }, [
          m('button.Button.Button--primary', { style: noWrapBtn, onclick: () => { this.housesPage = 1; this.loadHouses(); } }, '搜索'),
          m('button.Button', {
            style: noWrapBtn,
            onclick: () => { this.showHouseForm = true; this.houseForm = this.newHouseForm(); },
          }, '新增房屋'),
        ]),
      ]),
      this.housesError ? m('div.Alert.Alert--error', this.housesError) : null,
      this.bindHouseId !== null
        ? m('div', { style: 'border:1px solid #ddd; border-radius:6px; padding:12px; margin-bottom:12px;' }, [
            m('strong', '绑定认证人（按用户名搜索）'),
            m('div.Form-group', [
              m('input.FormControl', {
                type: 'text',
                style: { width: '100%', boxSizing: 'border-box' },
                value: this.bindUsername,
                placeholder: '输入用户名',
                oninput: (e: any) => { this.bindUsername = e.target.value; },
              }),
              m('div', { style: btnRowStyle }, [
                m('button.Button', { style: noWrapBtn, onclick: () => this.searchBindUsers() }, '搜索'),
                m('button.Button', { style: noWrapBtn, onclick: () => { this.bindHouseId = null; } }, '取消'),
              ]),
            ]),
            m('div.Form-group', [
              m('label', { style: { display: 'block', marginBottom: '4px' } }, '身份'),
              m('select.FormControl', { style: SELECT_STYLE, value: this.bindRole, onchange: (e: any) => { this.bindRole = e.target.value; } }, [
                m('option', { value: 'owner', style: OPTION_STYLE }, '业主（有业委会投票权）'),
                m('option', { value: 'family', style: OPTION_STYLE }, '住户（无业委会投票权）'),
                m('option', { value: 'tenant', style: OPTION_STYLE }, '租户（无业委会投票权）'),
              ]),
            ]),
            m('label', { style: { display: 'flex', gap: '6px', alignItems: 'center', marginBottom: '8px' } }, [
              m('input', {
                type: 'checkbox',
                checked: this.bindOverrideCap,
                onchange: (e: any) => { this.bindOverrideCap = !!e.target.checked; },
              }),
              '超过每户人数上限也绑定（管理员覆盖）',
            ]),
            this.bindResults.map((u: any) =>
              m('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '6px', alignItems: 'center', marginBottom: '4px' } }, [
                m('span', u.username),
                m('button.Button.Button--primary', { style: noWrapBtn, onclick: () => this.bindUser(this.bindHouseId as number, parseInt(u.id, 10)) }, '绑定'),
              ])
            ),
          ])
        : null,
      this.moveUser
        ? m('div', { style: 'border:1px solid #ddd; border-radius:6px; padding:12px; margin-bottom:12px;' }, [
            m('strong', '改房号：' + this.moveUser.username),
            m('div.Form-group', [
              m('label', { style: { display: 'block', marginBottom: '4px' } }, '正确的房号（搜索选择）'),
              m('input.FormControl', {
                type: 'text', style: { width: '100%', boxSizing: 'border-box' },
                value: this.moveHouseQuery, placeholder: '搜索楼栋/房号，如 41栋、1002',
                oninput: (e: any) => this.searchMoveHouses(e.target.value),
              }),
              this.moveHouse ? m('div', { style: { marginTop: '4px' } }, '已选：' + (this.moveHouse.label || '')) : null,
              this.moveHouseResults.length
                ? m('ul', { style: 'list-style:none; padding:0; margin:4px 0 0; border:1px solid #ddd; max-height:200px; overflow:auto;' },
                    this.moveHouseResults.map((h: any) => m('li', {
                      style: 'padding:6px 8px; cursor:pointer;',
                      onclick: () => { this.moveHouse = h; this.moveHouseQuery = h.label || ''; this.moveHouseResults = []; m.redraw(); },
                    }, h.label || `${h.community}${h.building}${h.unit}${h.room_no}`)))
                : null,
            ]),
            m('div.Form-group', [
              m('label', { style: { display: 'block', marginBottom: '4px' } }, '身份'),
              m('select.FormControl', { style: SELECT_STYLE, value: this.moveRole, onchange: (e: any) => { this.moveRole = e.target.value; } }, [
                m('option', { value: 'owner', style: OPTION_STYLE }, '业主（有业委会投票权）'),
                m('option', { value: 'family', style: OPTION_STYLE }, '住户（无业委会投票权）'),
                m('option', { value: 'tenant', style: OPTION_STYLE }, '租户（无业委会投票权）'),
              ]),
            ]),
            m('label', { style: { display: 'flex', gap: '6px', alignItems: 'center', marginBottom: '8px' } }, [
              m('input', { type: 'checkbox', checked: this.bindOverrideCap, onchange: (e: any) => { this.bindOverrideCap = !!e.target.checked; } }),
              '超过每户账号上限也改（管理员覆盖）',
            ]),
            m('div', { style: btnRowStyle }, [
              m('button.Button.Button--primary', { style: noWrapBtn, onclick: () => this.submitMove() }, '确认改房号'),
              m('button.Button', { style: noWrapBtn, onclick: () => { this.moveUser = null; } }, '取消'),
            ]),
          ])
        : null,
      this.showHouseForm && this.houseForm
        ? m('div', { style: 'border:1px solid #ddd; border-radius:6px; padding:12px; margin-bottom:12px;' }, [
            m('strong', this.houseForm.id ? '编辑房屋' : '新增房屋'),
            inputRow('小区', this.houseForm.community, (v) => { this.houseForm.community = v; }),
            inputRow('楼栋', this.houseForm.building, (v) => { this.houseForm.building = v; }),
            inputRow('单元', this.houseForm.unit, (v) => { this.houseForm.unit = v; }),
            inputRow('房号', this.houseForm.room_no, (v) => { this.houseForm.room_no = v; }),
            inputRow('户型', this.houseForm.layout_name, (v) => { this.houseForm.layout_name = v; }),
            inputRow('预测面积', this.houseForm.forecast_area, (v) => { this.houseForm.forecast_area = v; }),
            inputRow('套内面积', this.houseForm.inner_area, (v) => { this.houseForm.inner_area = v; }),
            inputRow('分摊面积', this.houseForm.shared_area, (v) => { this.houseForm.shared_area = v; }),
            inputRow('单价', this.houseForm.unit_price, (v) => { this.houseForm.unit_price = v; }),
            inputRow('总价', this.houseForm.sale_total_price, (v) => { this.houseForm.sale_total_price = v; }),
            inputRow('备注', this.houseForm.remark, (v) => { this.houseForm.remark = v; }),
            m('div', { style: btnRowStyle }, [
              m('button.Button.Button--primary', { style: noWrapBtn, disabled: this.houseSaving, onclick: () => this.saveHouse() }, this.houseSaving ? '保存中…' : '保存'),
              m('button.Button', { style: noWrapBtn, onclick: () => { this.showHouseForm = false; this.houseForm = null; } }, '取消'),
            ]),
          ])
        : null,
      this.housesLoading
        ? m('p', '加载中…')
        : this.houses.length === 0
          ? m('p', this.housesQ.trim() ? '没有符合条件的房屋。' : '暂无房屋。')
          : m('div', this.houses.map((h: any) =>
            m('div', { style: cardStyle }, [
              m('div', { style: { fontWeight: 'bold', marginBottom: '8px' } },
                `${h.community} ${h.building} ${h.unit} ${h.room_no}`),
              fieldLine('认证人', (h.certified_users || []).length === 0
                ? '未认证'
                : m('div', (h.certified_users || []).map((u: any) =>
                    m('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '6px', alignItems: 'center', marginBottom: '4px' } }, [
                      m('span', u.username + (u.role && u.role !== 'owner' ? `（${u.role === 'family' ? '家属' : '租户'}）` : '')),
                      m('button.Button', { style: noWrapBtn, onclick: () => { this.moveUser = u; this.moveFromHouseId = h.id; this.moveRole = u.role || 'owner'; this.moveHouse = null; this.moveHouseQuery = ''; } }, '改房号'),
                      m('button.Button', { style: noWrapBtn, onclick: () => this.unbindUser(h.id, u.id, u.username) }, '解绑'),
                    ])
                  ))),
              m('div', { style: btnRowStyle }, [
                m('button.Button', { style: noWrapBtn, onclick: () => { this.bindHouseId = h.id; this.bindUsername = ''; this.bindResults = []; } }, '绑定'),
                m('button.Button', {
                  style: noWrapBtn,
                  onclick: () => {
                    this.showHouseForm = true;
                    this.houseForm = { ...h, certified_users: undefined };
                  },
                }, '编辑'),
                m('button.Button', { style: noWrapBtn, onclick: () => this.deleteHouse(h.id) }, '删除'),
              ]),
            ])
          )),
      this.housesLoading ? null : pager(total, this.housesPage,
        this.housesMeta ? this.housesPage * 50 < total : this.houses.length >= 50,
        () => { this.housesPage--; this.loadHouses(); },
        () => { this.housesPage++; this.loadHouses(); }),
    ]);
  }

  // ---------------- invites ----------------

  loadInvites() {
    this.invitesError = null;
    this.invitesLoading = true;
    const params = [`page=${this.invitesPage}`, 'per_page=50'];
    if (this.invitesType) params.push(`type=${this.invitesType}`);
    if (this.invitesStatus) params.push(`status=${this.invitesStatus}`);
    req('GET', '/api/hooey/admin/invites?' + params.join('&')).then(
      (res: any) => {
        this.invites = res.data || [];
        this.invitesMeta = res.meta || null;
        this.invitesLoading = false;
        m.redraw();
      },
      () => {
        this.invitesError = '加载失败，请刷新重试。';
        this.invitesLoading = false;
        m.redraw();
      }
    );
  }

  searchGenHouses(q: string) {
    this.genHouseQuery = q;
    this.genHouse = null;
    if (this.genHouseTimer) clearTimeout(this.genHouseTimer);
    if (q.trim().length < 2) {
      this.genHouseResults = [];
      return;
    }
    this.genHouseTimer = setTimeout(() => {
      req('GET', '/api/hooey/residences/search?q=' + encodeURIComponent(q.trim())).then(
        (res: any) => {
          this.genHouseResults = res.data || [];
          m.redraw();
        },
        () => {
          this.genHouseResults = [];
          m.redraw();
        }
      );
    }, 300);
  }

  generateInvites() {
    if (this.invitesGenerating) return;
    if (this.genType === 'resident' && !this.genHouse) {
      this.invitesError = '住户邀请链接必须绑定房屋，请先搜索并选择房屋。';
      return;
    }
    this.invitesGenerating = true;
    this.invitesError = null;
    req('POST', '/api/hooey/admin/invites', {
      type: this.genType,
      count: this.genCount,
      max_uses: this.genMaxUses,
      expires_days: this.genDays === '' ? null : parseInt(this.genDays, 10),
      residence_id: this.genType === 'resident' && this.genHouse ? this.genHouse.id : null,
      batch_label: this.genBatch.trim() || null,
      access_days: this.genType === 'guest' ? this.genAccessDays : null,
    }).then(
      (res: any) => {
        this.invitesGenerating = false;
        // Plaintext codes are returned once; keep them visible until
        // the admin dismisses the panel.
        this.generatedCodes = res.data || [];
        this.invitesPage = 1;
        this.loadInvites();
        m.redraw();
      },
      (err: any) => {
        this.invitesGenerating = false;
        this.invitesError = errDetail(err, '生成失败。');
        m.redraw();
      }
    );
  }

  async revokeInvite(id: number, code: string) {
    if (!(await confirmAction(`确定作废邀请链接 ${code} 的剩余次数吗？作废后无法恢复，已兑换记录不受影响。`))) return;
    req('POST', '/api/hooey/admin/invites/' + id + '/revoke', {}).then(
      () => this.loadInvites(),
      (err: any) => {
        this.invitesError = (err && err.response && err.response.errors && err.response.errors[0] && err.response.errors[0].detail) || '作废失败。';
        m.redraw();
      }
    );
  }

  invitesPane() {
    const stats = (this.invitesMeta && this.invitesMeta.stats) || null;
    const total = this.invitesMeta ? this.invitesMeta.total : this.invites.length;
    return m('div', [
      m('h3', '邀请链接管理'),
      stats
        ? m('div', { style: 'margin-bottom:12px;' }, [
            m('strong', '统计'),
            m('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '8px', marginTop: '6px' } },
              Object.keys(TYPE_LABELS).map((t) => {
                const s = stats[t] || { unused: 0, partial: 0, used: 0, expired: 0, revoked: 0 };
                return m('div', { style: { ...cardStyle, marginBottom: '0', flex: '1 1 160px' } }, [
                  m('div', { style: { fontWeight: 'bold', marginBottom: '4px' } }, TYPE_LABELS[t]),
                  m('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '6px' } }, [
                    m('span', { style: noWrapBtn }, `未用 ${s.unused}`),
                    m('span', { style: noWrapBtn }, `部分已用 ${s.partial || 0}`),
                    m('span', { style: noWrapBtn }, `已用完 ${s.used}`),
                    m('span', { style: noWrapBtn }, `过期 ${s.expired}`),
                    m('span', { style: noWrapBtn }, `已作废 ${s.revoked}`),
                  ]),
                ]);
              })
            ),
          ])
        : null,
      m('div', { style: 'border:1px solid #ddd; border-radius:6px; padding:12px; margin-bottom:12px;' }, [
        m('strong', '生成邀请链接'),
        m('div.Form-group', [
          m('label', { style: { display: 'block', marginBottom: '4px' } }, '类型'),
          m('select.FormControl', { style: SELECT_STYLE, value: this.genType, onchange: (e: any) => { this.genType = e.target.value; this.genHouse = null; this.genHouseQuery = ''; this.genHouseResults = []; } },
            Object.keys(TYPE_LABELS).map((t) => m('option', { value: t, style: OPTION_STYLE }, TYPE_LABELS[t]))),
        ]),
        this.genType === 'resident' ? m('div.Form-group', [
          m('label', { style: { display: 'block', marginBottom: '4px' } }, '绑定房屋（搜索选择）'),
          m('input.FormControl', {
            type: 'text',
            style: { width: '100%', boxSizing: 'border-box' },
            value: this.genHouseQuery,
            placeholder: '搜索小区/楼栋/房号，如 41栋、1002',
            oninput: (e: any) => this.searchGenHouses(e.target.value),
          }),
          this.genHouse
            ? m('div', { style: { marginTop: '4px' } }, '已选：' + (this.genHouse.label || `${this.genHouse.community}${this.genHouse.building}${this.genHouse.unit}${this.genHouse.room_no}`))
            : null,
          this.genHouseResults.length
            ? m('ul', { style: 'list-style:none; padding:0; margin:4px 0 0; border:1px solid #ddd; max-height:200px; overflow:auto;' },
                this.genHouseResults.map((h: any) =>
                  m('li', {
                    style: 'padding:6px 8px; cursor:pointer;',
                    onclick: () => {
                      this.genHouse = h;
                      this.genHouseQuery = h.label || `${h.community}${h.building}${h.unit}${h.room_no}`;
                      this.genHouseResults = [];
                      m.redraw();
                    },
                  }, h.label || `${h.community}${h.building}${h.unit}${h.room_no}`)
                ))
            : null,
        ]) : null,
        inputRow('数量（1-100）', this.genCount, (v) => { this.genCount = parseInt(v, 10) || 0; }),
        inputRow('可用次数', this.genMaxUses, (v) => { this.genMaxUses = parseInt(v, 10) || 0; }),
        this.genType === 'guest'
          ? inputRow('受邀有效天数（1-365，到期自动取消）', this.genAccessDays, (v) => { this.genAccessDays = parseInt(v, 10) || 0; })
          : inputRow('有效天数（留空为永不过期）', this.genDays, (v) => { this.genDays = v; }),
        inputRow('批次标签（可选，如 2026-12交房第一批）', this.genBatch, (v) => { this.genBatch = v; }),
        m('button.Button.Button--primary', { style: noWrapBtn, disabled: this.invitesGenerating, onclick: () => this.generateInvites() }, this.invitesGenerating ? '生成中…' : '生成'),
        m('p', { style: { color: '#666', marginTop: '8px' } }, '邀请链接仅在生成时显示一次，请当场复制保存发放。'),
      ]),
      this.generatedCodes.length
        ? m('div', { style: 'border:1px solid #15803d; border-radius:6px; padding:12px; margin-bottom:12px;' }, [
            m('strong', '刚生成的邀请链接（仅显示这一次，请立即复制保存，点开直接注册）'),
            ...this.generatedCodes.map((c: any) =>
              m('div', { style: { marginTop: '6px' } }, [
                m('div', { style: { fontFamily: 'monospace', wordBreak: 'break-all' } },
                  inviteLink(c.code) + (c.assigned_residence ? `  ← ${c.assigned_residence.label}` : '')),
                m('button.Button', {
                  style: noWrapBtn,
                  onclick: () => { try { navigator.clipboard.writeText(inviteLink(c.code)); } catch (e) {} },
                }, '复制邀请链接'),
              ])
            ),
            m('div', { style: btnRowStyle }, [
              m('button.Button', { style: noWrapBtn, onclick: () => { this.generatedCodes = []; } }, '已保存，关闭'),
            ]),
          ])
        : null,
      m('div.Form-group', [
        m('label', { style: { display: 'block', marginBottom: '4px' } }, '筛选'),
        m('select.FormControl', { style: { ...SELECT_STYLE, marginBottom: '6px' }, value: this.invitesType, onchange: (e: any) => { this.invitesType = e.target.value; this.invitesPage = 1; this.loadInvites(); } }, [
          m('option', { value: '', style: OPTION_STYLE }, '全部类型'),
          ...Object.keys(TYPE_LABELS).map((t) => m('option', { value: t, style: OPTION_STYLE }, TYPE_LABELS[t])),
        ]),
        m('select.FormControl', { style: SELECT_STYLE, value: this.invitesStatus, onchange: (e: any) => { this.invitesStatus = e.target.value; this.invitesPage = 1; this.loadInvites(); } }, [
          m('option', { value: '', style: OPTION_STYLE }, '全部状态'),
          ...Object.keys(STATUS_LABELS).map((s) => m('option', { value: s, style: OPTION_STYLE }, STATUS_LABELS[s])),
        ]),
      ]),
      this.invitesError ? m('div.Alert.Alert--error', this.invitesError) : null,
      this.invitesLoading
        ? m('p', '加载中…')
        : this.invites.length === 0
          ? m('p', (this.invitesType || this.invitesStatus) ? '没有符合条件的邀请链接。' : '暂无邀请链接。')
          : m('div', this.invites.map((c: any) =>
        m('div', { style: cardStyle }, [
          m('div', { style: { fontWeight: 'bold', fontFamily: 'monospace', marginBottom: '8px', wordBreak: 'break-all' } }, c.code),
          fieldLine('类型', TYPE_LABELS[c.type] || c.type),
          c.type === 'resident' ? fieldLine('绑定房屋', c.assigned_residence ? c.assigned_residence.label : '未绑定') : null,
          c.batch_label ? fieldLine('批次', c.batch_label) : null,
          c.created_by ? fieldLine('生成人', c.created_by.username) : null,
          fieldLine('已用 / 可用', `${c.used_count} / ${c.max_uses}`),
          fieldLine('过期时间', c.expires_at || '永不过期'),
          c.access_days ? fieldLine('受邀有效天数', String(c.access_days)) : null,
          fieldLine('状态', STATUS_LABELS[c.status] || c.status),
          fieldLine('创建时间', c.created_at || ''),
          c.status === 'unused' || c.status === 'partial'
            ? m('div', { style: btnRowStyle }, [
                m('button.Button', { style: noWrapBtn, onclick: () => this.revokeInvite(c.id, c.code) }, c.status === 'partial' ? '作废剩余次数' : '作废'),
              ])
            : null,
        ])
      )),
      this.invitesLoading ? null : pager(total, this.invitesPage,
        this.invitesMeta ? this.invitesPage * 50 < total : this.invites.length >= 50,
        () => { this.invitesPage--; this.loadInvites(); },
        () => { this.invitesPage++; this.loadInvites(); }),
    ]);
  }

  // ---------------- settings ----------------

  loadSettings() {
    req('GET', '/api/hooey/admin/settings').then(
      (res: any) => {
        this.settings = res.data || null;
        if (this.settings) { this.genMaxUses = this.settings.default_invite_max_uses || 1; this.genDays = this.settings.default_invite_expires_days ? String(this.settings.default_invite_expires_days) : ''; }
        m.redraw();
      },
      () => {
        this.settingsError = '加载失败。';
        m.redraw();
      }
    );
    req('GET', '/api/groups').then(
      (res: any) => {
        this.groups = (res.data || []).map((g: any) => ({
          id: g.id,
          name: (g.attributes && (g.attributes.nameSingular || g.attributes.name)) || g.id,
        }));
        m.redraw();
      },
      () => {}
    );
  }

  saveSettings() {
    if (!this.settings) return;
    const body: any = {};
    ['group_resident', 'group_merchant', 'group_official'].forEach((k) => {
      const v = this.settings[k] ? this.settings[k].group_id : null;
      body[k] = v ? parseInt(v, 10) : null; // null clears the mapping
    });
    body.max_members_per_house = parseInt(this.settings.max_members_per_house, 10) || 0;
    body.allow_unbound_invites = !!this.settings.allow_unbound_invites;
    body.house_disputes_enabled = this.settings.house_disputes_enabled !== false;
    body.default_invite_max_uses = parseInt(this.settings.default_invite_max_uses, 10) || 1;
    body.default_invite_expires_days = parseInt(this.settings.default_invite_expires_days, 10) || 0;
    req('PATCH', '/api/hooey/admin/settings', body).then(
      (res: any) => {
        this.settings = res.data || null;
        this.settingsError = null;
        m.redraw();
      },
      (err: any) => {
        this.settingsError = errDetail(err, '保存失败。');
        m.redraw();
      }
    );
  }

  settingsPane() {
    // Render selects only once groups are loaded (see note in git
    // history: early render sticks on the first option), and compare
    // values as strings (settings returns numbers, /api/groups
    // returns string ids).
    if (!this.settings || this.groups.length === 0) return m('p', '加载中…');
    const rows: Array<[string, string]> = [
      ['group_resident', '认证住户组'],
      ['group_merchant', '商家组'],
      ['group_official', '公务/物业组'],
    ];
    const check = this.settings.self_check || null;
    return m('div', [
      m('h3', '设置：组映射与认证规则（改动即时生效）'),
      this.settingsError ? m('div.Alert.Alert--error', this.settingsError) : null,
      (this.settings.warnings || []).length
        ? m('div.Alert', (this.settings.warnings || []).join(' '))
        : null,
      ...rows.map(([key, label]) => {
        const cur = this.settings[key] || {};
        return m('div.Form-group', [
          m('label', { style: { display: 'block', marginBottom: '4px' } }, label),
          m('select.FormControl', {
            style: SELECT_STYLE,
            value: cur.group_id ? String(cur.group_id) : '',
            onchange: (e: any) => {
              if (!this.settings[key]) this.settings[key] = {};
              this.settings[key].group_id = e.target.value === '' ? null : parseInt(e.target.value, 10);
            },
          }, [
            m('option', { value: '', style: OPTION_STYLE }, '未设置（按组名自动解析）'),
            ...this.groups.map((g: any) => {
              const gid = parseInt(g.id, 10);
              const unsafe = gid === 1 || gid === 2;
              return m('option', {
                value: String(g.id),
                style: OPTION_STYLE,
                disabled: unsafe,
              }, `${g.name}（${g.id}）${unsafe ? ' — 不可映射' : gid === 3 || gid === 4 ? ' — 谨慎' : ''}`);
            }),
          ]),
          m('div', { style: { color: '#666', marginTop: '4px' } },
            cur.resolved_group_id
              ? `当前解析为：${cur.resolved_group_name}（${cur.resolved_group_id}，来源：${cur.resolved_source === 'setting' ? '设置' : '组名'}）`
              : '当前未能解析到任何组，该类邀请不会授予组。'),
        ]);
      }),
      inputRow('每户账号上限（含业主，0 为不限，默认 6）', this.settings.max_members_per_house,
        (v) => { this.settings.max_members_per_house = v; }),
      m('label', { style: { display: 'flex', gap: '6px', alignItems: 'center', marginBottom: '12px' } }, [
        m('input', {
          type: 'checkbox',
          checked: !!this.settings.allow_unbound_invites,
          onchange: (e: any) => { this.settings.allow_unbound_invites = !!e.target.checked; },
        }),
        '允许未绑定房屋的旧住户邀请链接注册时自选房屋（通用业主邀请链接不受此开关影响）',
      ]),
      m('label', { style: { display: 'flex', gap: '6px', alignItems: 'center', marginBottom: '12px' } }, [
        m('input', {
          type: 'checkbox',
          checked: this.settings.house_disputes_enabled !== false,
          onchange: (e: any) => { this.settings.house_disputes_enabled = !!e.target.checked; },
        }),
        '房号异议（默认开：同户成员在「我的房屋」互看本户账号并举报冒填/填错；关闭后前台隐藏且不能新举报，已有待处理仍可在「房号异议」页签处理）',
      ]),
      inputRow('邀请链接默认可用次数（1-100）', this.settings.default_invite_max_uses,
        (v) => { this.settings.default_invite_max_uses = v; }),
      inputRow('邀请链接默认有效天数（0 为不限）', this.settings.default_invite_expires_days,
        (v) => { this.settings.default_invite_expires_days = v; }),
      m('button.Button.Button--primary', { style: noWrapBtn, onclick: () => this.saveSettings() }, '保存设置'),
      check
        ? m('div', { style: 'margin-top:20px;' }, [
            m('h3', '自检'),
            (check.warnings || []).length
              ? m('div', (check.warnings || []).map((w: string) => m('div.Alert', { style: { marginBottom: '6px' } }, w)))
              : m('p', '无警告。'),
            fieldLine('房屋总数', String(check.residences_total)),
            fieldLine('认证人数（活跃 / 总）', `${check.membership_counts.active} / ${check.membership_counts.total}`),
            fieldLine('有认证人的房屋', String(check.membership_counts.houses_with_members)),
            fieldLine('超过人数上限的房屋', String(check.membership_counts.over_cap_houses)),
            fieldLine('邀请链接（总 / 已绑定 / 未绑定旧码可用 / 已作废）',
              `${check.invite_stats.total} / ${check.invite_stats.bound} / ${check.invite_stats.unbound_active_resident} / ${check.invite_stats.revoked}`),
            fieldLine('待审核纠错', String(check.corrections_pending)),
            fieldLine('待处理房号异议', String(check.house_disputes_pending ?? 0)),
            fieldLine('缺少的预期组', (check.missing_groups || []).join('、') || '无'),
          ])
        : null,
    ]);
  }

  // ---------------- eligibility ----------------

  loadEligibility() {
    req('GET', '/api/hooey/admin/poll-eligibility').then(
      (res: any) => {
        this.eligibility = res.data || null;
        this.eligibilityError = null;
        m.redraw();
      },
      (err: any) => {
        const status = err && (err.status || (err.response && err.response.status));
        this.eligibilityError = status === 404
          ? '投票资格接口不可用：poll-guard 插件未安装或未启用。启用后刷新本页即可查看。'
          : '加载失败，请刷新重试。';
        m.redraw();
      }
    );
  }

  eligibilityPane() {
    if (this.eligibilityError) return m('div.Alert.Alert--error', this.eligibilityError);
    if (!this.eligibility) return m('p', '加载中…');
    const e = this.eligibility;
    const nameList = (arr: any[]) => (arr || []).map((g: any) => `${g.name || ''}（${g.id}）`).join('、') || '无';
    return m('div', [
      m('h3', '业委会投票资格（只读，实时读取授权表与投票补丁规则）'),
      fieldLine(`授权可投组（tag${e.committee_tag_id}.discussion.polls.vote 授权）`, nameList(e.vote_grant_groups)),
      fieldLine('补丁禁投组（物业、商家，双重身份也挡）', nameList(e.denied_groups)),
      fieldLine('规则允许组（补丁中明确允许）', nameList(e.allowed_by_policy_groups)),
      fieldLine('附加身份组（1+n，不纳入资格判定）', nameList(e.supplementary_groups)),
      m('div', (e.matrix || []).map((row: any) =>
        m('div', { style: cardStyle }, [
          m('div', { style: { fontWeight: 'bold', marginBottom: '8px' } }, `${row.name || ''}（${row.id}）`),
          fieldLine('投票结果', row.result === 'allowed' ? '能投' : row.result === 'supplementary' ? '不影响资格' : '禁投'),
          fieldLine('依据', REASON_LABELS[row.reason] || row.reason),
        ])
      )),
      m('p', '说明：业委会投票资格看基础身份（认证业主）；业委会筹备组、楼栋联络员、小区志愿者是附加身份（1+n），不纳入资格判定，认证业主同时持有这些身份仍可投票。管理员不受上述限制；游客无法投票。'),
    ]);
  }

  // ---------------- corrections ----------------

  loadCorrections() {
    this.correctionsLoading = true;
    this.correctionsError = null;
    const params = ['page=1', 'per_page=50'];
    if (this.correctionsStatus) params.push('status=' + this.correctionsStatus);
    req('GET', '/api/hooey/admin/residence-corrections?' + params.join('&')).then(
      (res: any) => {
        this.corrections = res.data || [];
        this.correctionsMeta = res.meta || null;
        this.correctionsLoading = false;
        m.redraw();
      },
      (err: any) => {
        this.correctionsError = errDetail(err, '加载失败，请刷新重试。');
        this.correctionsLoading = false;
        m.redraw();
      }
    );
  }

  async reviewCorrection(c: any, action: string) {
    const label = action === 'approve' ? '通过' : '驳回';
    if (!(await confirmAction(`确定${label} ${c.username || ''} 的纠错申请吗？`))) return;
    req('POST', '/api/hooey/admin/residence-corrections/' + c.id + '/' + action, {
      override_cap: this.correctionOverride,
    }).then(
      () => this.loadCorrections(),
      (err: any) => {
        this.correctionsError = errDetail(err, '审核失败。');
        m.redraw();
      }
    );
  }

  correctionsPane() {
    return m('div', [
      m('h3', '认证纠错审核'),
      m('div.Form-group', [
        m('label', { style: { display: 'block', marginBottom: '4px' } }, '状态筛选'),
        m('select.FormControl', {
          style: SELECT_STYLE,
          value: this.correctionsStatus,
          onchange: (e: any) => { this.correctionsStatus = e.target.value; this.loadCorrections(); },
        }, [
          m('option', { value: '', style: OPTION_STYLE }, '全部'),
          ...Object.keys(CORRECTION_STATUS_LABELS).map((st) =>
            m('option', { value: st, style: OPTION_STYLE }, CORRECTION_STATUS_LABELS[st])),
        ]),
      ]),
      m('label', { style: { display: 'flex', gap: '6px', alignItems: 'center', marginBottom: '12px' } }, [
        m('input', {
          type: 'checkbox',
          checked: this.correctionOverride,
          onchange: (e: any) => { this.correctionOverride = !!e.target.checked; },
        }),
        '通过时超过每户人数上限也迁移（管理员覆盖）',
      ]),
      this.correctionsError ? m('div.Alert.Alert--error', this.correctionsError) : null,
      this.correctionsLoading
        ? m('p', '加载中…')
        : this.corrections.length === 0
          ? m('p', '暂无纠错申请。')
          : m('div', this.corrections.map((c: any) =>
              m('div', { style: cardStyle }, [
                m('div', { style: { fontWeight: 'bold', marginBottom: '8px' } },
                  `${c.username || c.user_id}：${c.current_residence ? c.current_residence.label + ' → ' : ''}${c.requested_residence ? c.requested_residence.label : ''}`),
                fieldLine('状态', CORRECTION_STATUS_LABELS[c.status] || c.status),
                fieldLine('原因', c.reason),
                fieldLine('提交时间', c.created_at || ''),
                c.review_note ? fieldLine('审核备注', c.review_note) : null,
                c.status === 'pending'
                  ? m('div', { style: btnRowStyle }, [
                      m('button.Button.Button--primary', { style: noWrapBtn, onclick: () => this.reviewCorrection(c, 'approve') }, '通过'),
                      m('button.Button', { style: noWrapBtn, onclick: () => this.reviewCorrection(c, 'reject') }, '驳回'),
                    ])
                  : null,
              ])
            )),
    ]);
  }



  // ---------------- house disputes （房号异议） ----------------

  loadDisputes() {
    this.disputesLoading = true;
    this.disputesError = null;
    const params = ['page=1', 'per_page=50'];
    if (this.disputesStatus) params.push('status=' + this.disputesStatus);
    req('GET', '/api/hooey/admin/house-disputes?' + params.join('&')).then(
      (res: any) => {
        this.disputes = res.data || [];
        this.disputesMeta = res.meta || null;
        this.disputesLoading = false;
        m.redraw();
      },
      (err: any) => {
        this.disputesError = errDetail(err, '加载失败，请刷新重试。');
        this.disputesLoading = false;
        m.redraw();
      }
    );
  }

  async reviewDispute(d: any, action: string) {
    const label = action === 'revoke' ? '撤销被举报认证' : '驳回异议';
    const who = (d.house_label || '') + ' · ' + (d.reported_name || d.reported_username || d.reported_user_id);
    if (!(await confirmAction('确定' + label + '吗？' + who
      + (action === 'revoke' ? '。撤销后该账号失去本户认证（无其他房屋时同时移出认证住户组），举报人与被举报人都会收到站内通知。' : '。被举报认证保留，举报人与被举报人都会收到站内通知。')))) return;
    req('POST', '/api/hooey/admin/house-disputes/' + d.id + '/' + action, {
      review_note: this.disputeNote.trim(),
    }).then(
      () => { this.disputeNote = ''; this.loadDisputes(); },
      (err: any) => {
        this.disputesError = errDetail(err, '处理失败。');
        m.redraw();
      }
    );
  }

  disputesPane() {
    return m('div', [
      m('h3', '房号异议处理' + (this.disputesMeta ? '（待处理 ' + (this.disputesMeta.pending ?? 0) + '）' : '')),
      m('p', '同户成员举报本户账号冒填/填错房号。驳回异议保留被举报认证；撤销被举报认证移除其本户认证。真实住户填错房号的，用「房屋管理」的改房号迁移，不要撤销。全部处理留记录并站内通知管理员、举报人、被举报人。'),
      m('div.Form-group', [
        m('label', { style: { display: 'block', marginBottom: '4px' } }, '状态筛选'),
        m('select.FormControl', {
          style: SELECT_STYLE,
          value: this.disputesStatus,
          onchange: (e: any) => { this.disputesStatus = e.target.value; this.loadDisputes(); },
        }, [
          m('option', { value: '', style: OPTION_STYLE }, '全部记录'),
          ...Object.keys(DISPUTE_STATUS_LABELS).map((st) =>
            m('option', { value: st, style: OPTION_STYLE }, DISPUTE_STATUS_LABELS[st])),
        ]),
      ]),
      inputRow('处理备注（可选，随通知发给举报人与被举报人）', this.disputeNote,
        (v) => { this.disputeNote = v; }),
      this.disputesError ? m('div.Alert.Alert--error', this.disputesError) : null,
      this.disputesLoading
        ? m('p', '加载中…')
        : this.disputes.length === 0
          ? m('p', '暂无房号异议。')
          : m('div', this.disputes.map((d: any) =>
              m('div', { style: cardStyle }, [
                m('div', { style: { fontWeight: 'bold', marginBottom: '8px' } },
                  (d.house_label || '') + '：' + (d.reporter_name || '') + ' 举报 ' + (d.reported_name || '')),
                fieldLine('状态', DISPUTE_STATUS_LABELS[d.status] || d.status),
                fieldLine('举报人', (d.reporter_name || '') + (d.reporter_username ? '（' + d.reporter_username + '）' : '')),
                fieldLine('被举报人', (d.reported_name || '') + (d.reported_username ? '（' + d.reported_username + '）' : '')
                  + ' · ' + (MEMBER_ROLE_LABELS[d.reported_role] || d.reported_role || '')
                  + (d.status === 'pending' ? (d.reported_still_member ? ' · 仍为本户认证成员' : ' · 已不在本户名下') : '')),
                fieldLine('本户账号数', String(d.house_member_count ?? '')),
                fieldLine('举报理由', d.reason),
                fieldLine('提交时间', d.created_at || ''),
                d.reviewed_at ? fieldLine('处理', (d.reviewer_username || d.reviewed_by || '') + ' · ' + d.reviewed_at) : null,
                d.review_note ? fieldLine('处理备注', d.review_note) : null,
                d.status === 'pending'
                  ? m('div', { style: btnRowStyle }, [
                      m('button.Button', { style: noWrapBtn, onclick: () => this.reviewDispute(d, 'reject') }, '驳回异议'),
                      m('button.Button.Button--primary', { style: noWrapBtn, onclick: () => this.reviewDispute(d, 'revoke') }, '撤销被举报认证'),
                    ])
                  : null,
              ])
            )),
    ]);
  }

  // ---------------- roles & temporary guests ----------------

  rolesData: any = null;
  rolesLoading: boolean = false;
  rolesError: string | null = null;
  appointUsername: string = '';
  appointRole: string = 'liaison';
  guestExtendDays: number = 30;
  electionForm: any = null;

  loadRoles() {
    this.rolesLoading = true;
    req('GET', '/api/hooey/admin/roles').then(
      (res: any) => { this.rolesData = res.data || null; this.rolesLoading = false; m.redraw(); },
      (err: any) => { this.rolesError = errDetail(err, '加载失败。'); this.rolesLoading = false; m.redraw(); }
    );
  }

  async roleAction(body: any, confirmMsg?: string) {
    if (confirmMsg && !(await confirmAction(confirmMsg))) return;
    this.rolesError = null;
    req('POST', '/api/hooey/admin/roles', body).then(
      (res: any) => { this.rolesData = res.data || this.rolesData; m.redraw(); },
      (err: any) => { this.rolesError = errDetail(err, '操作失败。'); m.redraw(); }
    );
  }

  rolesPane() {
    const d = this.rolesData || { records: [], members: [], guests: [] };
    if (!this.electionForm && d.election_config) this.electionForm = { ...d.election_config };
    const voting = (d.records || []).filter((r: any) => r.status === 'voting');
    const statusLabels: Record<string, string> = {
      pending: '待审核（旧）', voting: '竞选投票中', approved: '已当选', rejected: '未当选',
      revoked: '已取消', cancelled: '竞选已取消', active: '有效', expired: '已到期',
    };
    const sourceLabels: Record<string, string> = { apply: '竞选申请', appoint: '特殊任命', system: '自动' };
    const postLink = (r: any) => r.discussion_id
      ? m('a', { href: '/d/' + r.discussion_id, target: '_blank', rel: 'noopener' }, '竞选帖')
      : '无';
    return m('div', [
      m('h3', '身份与临时受邀'),
      m('p', '楼栋联络员、业委会筹备组、小区志愿者、业委会成员仅认证住户可申请；申请自动在业委会筹备板块发竞选帖，认证住户投票，达标当选。后台不直接审核通过，只做截止公布与违规取消。临时受邀人员用限时邀请链接注册，到期自动取消。'),
      this.rolesError ? m('div.Alert.Alert--error', this.rolesError) : null,
      this.rolesLoading ? m('p', '加载中…') : null,

      m('h4', '选举设置'),
      this.electionForm
        ? m('div', { style: cardStyle }, [
            inputRow('投票天数（1-60）', this.electionForm.vote_days, (v) => { this.electionForm.vote_days = parseInt(v, 10) || 7; }),
            inputRow('最低赞成票', this.electionForm.min_support, (v) => { this.electionForm.min_support = parseInt(v, 10) || 3; }),
            m('label', { style: { display: 'flex', gap: '6px', alignItems: 'center', marginBottom: '12px' } }, [
              m('input', {
                type: 'checkbox',
                checked: !!this.electionForm.require_majority,
                onchange: (e: any) => { this.electionForm.require_majority = !!e.target.checked; },
              }),
              '须赞成多于反对',
            ]),
            inputRow('竞选板块标签 slug', this.electionForm.tag_slug, (v) => { this.electionForm.tag_slug = v; }),
            m('button.Button.Button--primary', {
              style: noWrapBtn,
              onclick: () => this.roleAction({ action: 'election-settings', ...this.electionForm }),
            }, '保存选举设置'),
          ])
        : m('p', '加载中…'),

      m('h4', '竞选投票中（' + voting.length + '）'),
      voting.length === 0
        ? m('p', '暂无进行中的竞选。')
        : m('div', voting.map((r: any) =>
            m('div', { style: cardStyle }, [
              m('div', { style: { fontWeight: 'bold', marginBottom: '8px' } },
                r.username + ' 竞选 ' + r.role_label + (r.scope ? '（' + r.scope + '）' : '')),
              r.note ? fieldLine('申请说明', r.note) : null,
              fieldLine('票数', '赞成 ' + (r.support || 0) + ' · 反对 ' + (r.oppose || 0)),
              fieldLine('投票截止', r.vote_ends_at || ''),
              fieldLine('竞选帖', postLink(r)),
              m('div', { style: btnRowStyle }, [
                m('button.Button.Button--primary', {
                  style: noWrapBtn,
                  onclick: () => this.roleAction({ action: 'publish', id: r.id }, '确定截止投票并公布结果吗？达标将自动入组。'),
                }, '截止公布'),
                m('button.Button', {
                  style: noWrapBtn,
                  onclick: () => this.roleAction({ action: 'cancel', id: r.id }, '确定取消该竞选吗？（违规处理，不入组）'),
                }, '取消竞选'),
              ]),
            ])
          )),

      m('h4', '管理员特殊任命（非选举，特殊情况用）'),
      m('div', { style: cardStyle }, [
        inputRow('用户名', this.appointUsername, (v) => { this.appointUsername = v; }, '认证住户的用户名'),
        m('div.Form-group', [
          m('label', { style: { display: 'block', marginBottom: '4px' } }, '身份'),
          m('select.FormControl', { style: SELECT_STYLE, value: this.appointRole, onchange: (e: any) => { this.appointRole = e.target.value; } }, [
            m('option', { value: 'liaison', style: OPTION_STYLE }, '楼栋联络员'),
            m('option', { value: 'hoa_prep', style: OPTION_STYLE }, '业委会筹备组'),
            m('option', { value: 'volunteer', style: OPTION_STYLE }, '小区志愿者'),
            m('option', { value: 'hoa_member', style: OPTION_STYLE }, '业委会成员'),
          ]),
        ]),
        m('button.Button.Button--primary', {
          style: noWrapBtn,
          onclick: () => this.roleAction({ action: 'appoint', username: this.appointUsername.trim(), role: this.appointRole }, '这是非选举的特殊任命，确定继续吗？'),
        }, '特殊任命'),
      ]),

      m('h4', '当前身份成员（' + (d.members || []).length + '）'),
      (d.members || []).length === 0
        ? m('p', '暂无。')
        : m('div', d.members.map((mm: any) =>
            m('div', { style: cardStyle }, [
              m('div', { style: { fontWeight: 'bold' } }, mm.username + ' · ' + mm.role_label),
              m('div', { style: btnRowStyle }, [
                m('button.Button', {
                  style: noWrapBtn,
                  onclick: () => this.roleAction({ action: 'revoke', user_id: mm.user_id, role: mm.role }, '确定取消 ' + mm.username + ' 的' + mm.role_label + '身份吗？'),
                }, '取消身份'),
              ]),
            ])
          )),

      m('h4', '临时受邀人员（' + (d.guests || []).length + '）'),
      (d.guests || []).length === 0
        ? m('p', '暂无。生成限时邀请链接后，注册者会出现在这里。')
        : m('div', [
            inputRow('延期天数', this.guestExtendDays, (v) => { this.guestExtendDays = parseInt(v, 10) || 30; }),
            ...d.guests.map((g: any) =>
              m('div', { style: cardStyle }, [
                m('div', { style: { fontWeight: 'bold', marginBottom: '8px' } }, g.username),
                fieldLine('状态', statusLabels[g.status] || g.status),
                fieldLine('到期', g.expires_at || ''),
                m('div', { style: btnRowStyle }, [
                  m('button.Button', { style: noWrapBtn, onclick: () => this.roleAction({ action: 'guest-extend', user_id: g.user_id, days: this.guestExtendDays }) }, '延期'),
                  g.status === 'active'
                    ? m('button.Button', { style: noWrapBtn, onclick: () => this.roleAction({ action: 'guest-revoke', user_id: g.user_id }, '确定立即取消 ' + g.username + ' 的临时受邀资格吗？') }, '立即取消')
                    : null,
                ]),
              ])
            ),
          ]),

      m('h4', '竞选与身份记录'),
      (d.records || []).length === 0
        ? m('p', '暂无记录。')
        : m('div', d.records.map((r: any) =>
            m('div', { style: cardStyle }, [
              m('div', { style: { fontWeight: 'bold', marginBottom: '8px' } },
                r.username + ' · ' + r.role_label + (r.scope ? '（' + r.scope + '）' : '')),
              fieldLine('状态', (statusLabels[r.status] || r.status) + ' · ' + (sourceLabels[r.source] || r.source)),
              fieldLine('票数', '赞成 ' + (r.support || 0) + ' · 反对 ' + (r.oppose || 0)),
              fieldLine('竞选帖', postLink(r)),
              r.note ? fieldLine('申请说明', r.note) : null,
              r.review_note ? fieldLine('结果', r.review_note) : null,
              r.reviewer ? fieldLine('公布/处理人', r.reviewer) : null,
              fieldLine('时间', r.created_at || ''),
            ])
          )),
    ]);
  }

  // ---------------- page shell ----------------

  switchTab(tab: string) {
    this.tab = tab;
    if (tab === 'invites' && !this.invitesMeta) this.loadInvites();
    if (tab === 'corrections' && !this.correctionsMeta) this.loadCorrections();
    if (tab === 'disputes' && !this.disputesMeta) this.loadDisputes();
    if (tab === 'settings' && !this.settings) this.loadSettings();
    if (tab === 'eligibility' && !this.eligibility) this.loadEligibility();
    if (tab === 'roles' && !this.rolesData) this.loadRoles();
  }

  content() {
    return m('div.container', [
      m('h2', '房屋与邀请链接'),
      m('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '6px', margin: '12px 0' } }, [
        m('button.Button' + (this.tab === 'houses' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('houses') }, '房屋管理'),
        m('button.Button' + (this.tab === 'invites' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('invites') }, '邀请链接管理'),
        m('button.Button' + (this.tab === 'corrections' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('corrections') }, '认证纠错'),
        m('button.Button' + (this.tab === 'disputes' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('disputes') }, '房号异议'),
        m('button.Button' + (this.tab === 'settings' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('settings') }, '设置'),
        m('button.Button' + (this.tab === 'eligibility' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('eligibility') }, '投票资格'),
        m('button.Button' + (this.tab === 'roles' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('roles') }, '身份与临时受邀'),
      ]),
      this.tab === 'houses' ? this.housesPane() : null,
      this.tab === 'invites' ? this.invitesPane() : null,
      this.tab === 'corrections' ? this.correctionsPane() : null,
      this.tab === 'disputes' ? this.disputesPane() : null,
      this.tab === 'settings' ? this.settingsPane() : null,
      this.tab === 'eligibility' ? this.eligibilityPane() : null,
      this.tab === 'roles' ? this.rolesPane() : null,
    ]);
  }
}

app.initializers.add('leungking-residences-admin', () => {
  (app as any).registry.for('leungking-residences').registerPage(ResidencesAdminPage);
});
