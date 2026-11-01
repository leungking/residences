import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import m from 'mithril';

const TYPE_LABELS: Record<string, string> = {
  owner: '业主码',
  resident: '住户码',
  merchant: '商家码',
  official: '公务码',
};
const STATUS_LABELS: Record<string, string> = {
  unused: '未用',
  used: '已用',
  expired: '过期',
  revoked: '已作废',
};
const REASON_LABELS: Record<string, string> = {
  grant: '授权',
  'policy-allow': '规则允许',
  'policy-deny': '补丁禁投',
  'no-grant': '无授权',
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

  invites: any[] = [];
  invitesMeta: any = null;
  invitesLoading: boolean = false;
  invitesGenerating: boolean = false;
  invitesType: string = '';
  invitesStatus: string = '';
  invitesPage: number = 1;
  invitesError: string | null = null;
  genType: string = 'resident';
  genCount: number = 10;
  genMaxUses: number = 1;
  genDays: string = '';

  groups: any[] = [];
  settings: any = null;
  settingsError: string | null = null;

  eligibility: any = null;
  eligibilityError: string | null = null;

  oninit(vnode: any) {
    super.oninit(vnode);
    this.loadHouses();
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

  deleteHouse(id: number) {
    if (!window.confirm('确定删除这套房屋吗？（已有认证人的房屋无法删除，需先解绑。）')) return;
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
    req('POST', '/api/hooey/admin/residences/' + houseId + '/bind', { user_id: userId }).then(
      () => {
        this.bindHouseId = null;
        this.bindUsername = '';
        this.bindResults = [];
        this.loadHouses();
      },
      () => {
        this.housesError = '绑定失败。';
        m.redraw();
      }
    );
  }

  unbindUser(houseId: number, userId: number, username: string) {
    if (!window.confirm(`确定解绑 ${username} 与这套房的认证吗？（同时会撤销对应的邀请码兑换记录。）`)) return;
    req('DELETE', '/api/hooey/admin/residences/' + houseId + '/bind/' + userId).then(
      () => this.loadHouses(),
      () => {
        this.housesError = '解绑失败。';
        m.redraw();
      }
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
            this.bindResults.map((u: any) =>
              m('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '6px', alignItems: 'center', marginBottom: '4px' } }, [
                m('span', u.username),
                m('button.Button.Button--primary', { style: noWrapBtn, onclick: () => this.bindUser(this.bindHouseId as number, parseInt(u.id, 10)) }, '绑定'),
              ])
            ),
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
                      m('span', u.username),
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

  generateInvites() {
    if (this.invitesGenerating) return;
    this.invitesGenerating = true;
    req('POST', '/api/hooey/admin/invites', {
      type: this.genType,
      count: this.genCount,
      max_uses: this.genMaxUses,
      expires_days: this.genDays === '' ? null : parseInt(this.genDays, 10),
    }).then(
      () => {
        this.invitesGenerating = false;
        this.invitesPage = 1;
        this.loadInvites();
      },
      (err: any) => {
        this.invitesGenerating = false;
        this.invitesError = (err && err.response && err.response.errors && err.response.errors[0] && err.response.errors[0].detail) || '生成失败。';
        m.redraw();
      }
    );
  }

  revokeInvite(id: number, code: string) {
    if (!window.confirm(`确定作废邀请码 ${code} 吗？作废后无法恢复。`)) return;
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
      m('h3', '邀请码管理（邀请码仍由管理员生成发放，用户个人不生成）'),
      stats
        ? m('div', { style: 'margin-bottom:12px;' }, [
            m('strong', '统计'),
            m('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '8px', marginTop: '6px' } },
              Object.keys(TYPE_LABELS).map((t) => {
                const s = stats[t] || { unused: 0, used: 0, expired: 0, revoked: 0 };
                return m('div', { style: { ...cardStyle, marginBottom: '0', flex: '1 1 160px' } }, [
                  m('div', { style: { fontWeight: 'bold', marginBottom: '4px' } }, TYPE_LABELS[t]),
                  m('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '6px' } }, [
                    m('span', { style: noWrapBtn }, `未用 ${s.unused}`),
                    m('span', { style: noWrapBtn }, `已用 ${s.used}`),
                    m('span', { style: noWrapBtn }, `过期 ${s.expired}`),
                    m('span', { style: noWrapBtn }, `已作废 ${s.revoked}`),
                  ]),
                ]);
              })
            ),
          ])
        : null,
      m('div', { style: 'border:1px solid #ddd; border-radius:6px; padding:12px; margin-bottom:12px;' }, [
        m('strong', '生成邀请码'),
        m('div.Form-group', [
          m('label', { style: { display: 'block', marginBottom: '4px' } }, '类型'),
          m('select.FormControl', { style: SELECT_STYLE, value: this.genType, onchange: (e: any) => { this.genType = e.target.value; } },
            Object.keys(TYPE_LABELS).map((t) => m('option', { value: t, style: OPTION_STYLE }, TYPE_LABELS[t]))),
        ]),
        inputRow('数量（1-100）', this.genCount, (v) => { this.genCount = parseInt(v, 10) || 0; }),
        inputRow('可用次数', this.genMaxUses, (v) => { this.genMaxUses = parseInt(v, 10) || 0; }),
        inputRow('有效天数（留空为永不过期）', this.genDays, (v) => { this.genDays = v; }),
        m('button.Button.Button--primary', { style: noWrapBtn, disabled: this.invitesGenerating, onclick: () => this.generateInvites() }, this.invitesGenerating ? '生成中…' : '生成'),
      ]),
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
          ? m('p', (this.invitesType || this.invitesStatus) ? '没有符合条件的邀请码。' : '暂无邀请码。')
          : m('div', this.invites.map((c: any) =>
        m('div', { style: cardStyle }, [
          m('div', { style: { fontWeight: 'bold', fontFamily: 'monospace', marginBottom: '8px', wordBreak: 'break-all' } }, c.code),
          fieldLine('类型', TYPE_LABELS[c.type] || c.type),
          fieldLine('已用 / 可用', `${c.used_count} / ${c.max_uses}`),
          fieldLine('过期时间', c.expires_at || '永不过期'),
          fieldLine('状态', STATUS_LABELS[c.status] || c.status),
          fieldLine('创建时间', c.created_at || ''),
          c.status === 'unused'
            ? m('div', { style: btnRowStyle }, [
                m('button.Button', { style: noWrapBtn, onclick: () => this.revokeInvite(c.id, c.code) }, '作废'),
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
      if (this.settings[k] && this.settings[k].group_id) body[k] = parseInt(this.settings[k].group_id, 10);
    });
    req('PATCH', '/api/hooey/admin/settings', body).then(
      (res: any) => {
        this.settings = res.data || null;
        this.settingsError = null;
        m.redraw();
      },
      (err: any) => {
        this.settingsError = (err && err.response && err.response.errors && err.response.errors[0] && err.response.errors[0].detail) || '保存失败。';
        m.redraw();
      }
    );
  }

  settingsPane() {
    // BUG FIX: the selects used to render as soon as `settings` arrived,
    // while `groups` was still empty. A select rendered with no matching
    // option falls back to its first option in the browser (管理员 1),
    // and mithril does not re-apply an unchanged `value` attr when the
    // options arrive later, so all three boxes stayed stuck on 管理员 (1)
    // even though the saved values were 6/12/13. Render the selects only
    // once groups are loaded, and compare values as strings (settings
    // returns numbers, /api/groups returns string ids).
    if (!this.settings || this.groups.length === 0) return m('p', '加载中…');
    const rows: Array<[string, string]> = [
      ['group_resident', '认证住户组'],
      ['group_merchant', '商家组'],
      ['group_official', '公务组'],
    ];
    return m('div', [
      m('h3', '设置：邀请码对应的组映射（改动即时生效，此前只能改数据库）'),
      this.settingsError ? m('div.Alert.Alert--error', this.settingsError) : null,
      ...rows.map(([key, label]) =>
        m('div.Form-group', [
          m('label', { style: { display: 'block', marginBottom: '4px' } }, label),
          m('select.FormControl', {
            style: SELECT_STYLE,
            value: this.settings[key] ? String(this.settings[key].group_id) : '',
            onchange: (e: any) => {
              if (!this.settings[key]) this.settings[key] = {};
              this.settings[key].group_id = parseInt(e.target.value, 10);
            },
          }, this.groups.map((g: any) => m('option', { value: String(g.id), style: OPTION_STYLE }, `${g.name}（${g.id}）`))),
        ])
      ),
      m('button.Button.Button--primary', { style: noWrapBtn, onclick: () => this.saveSettings() }, '保存设置'),
    ]);
  }

  // ---------------- eligibility ----------------

  loadEligibility() {
    req('GET', '/api/hooey/admin/poll-eligibility').then(
      (res: any) => {
        this.eligibility = res.data || null;
        m.redraw();
      },
      () => {
        this.eligibilityError = '加载失败。';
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
      m('div', (e.matrix || []).map((row: any) =>
        m('div', { style: cardStyle }, [
          m('div', { style: { fontWeight: 'bold', marginBottom: '8px' } }, `${row.name || ''}（${row.id}）`),
          fieldLine('投票结果', row.result === 'allowed' ? '能投' : '禁投'),
          fieldLine('依据', REASON_LABELS[row.reason] || row.reason),
        ])
      )),
      m('p', '说明：业委会投票仅认证住户可投；管理员不受上述限制（后台直接放行）；游客无法投票。'),
    ]);
  }

  // ---------------- page shell ----------------

  switchTab(tab: string) {
    this.tab = tab;
    if (tab === 'invites' && !this.invitesMeta) this.loadInvites();
    if (tab === 'settings' && !this.settings) this.loadSettings();
    if (tab === 'eligibility' && !this.eligibility) this.loadEligibility();
  }

  content() {
    return m('div.container', [
      m('h2', '房屋与邀请码'),
      m('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '6px', margin: '12px 0' } }, [
        m('button.Button' + (this.tab === 'houses' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('houses') }, '房屋管理'),
        m('button.Button' + (this.tab === 'invites' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('invites') }, '邀请码管理'),
        m('button.Button' + (this.tab === 'settings' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('settings') }, '设置'),
        m('button.Button' + (this.tab === 'eligibility' ? '.Button--primary' : ''), { style: noWrapBtn, onclick: () => this.switchTab('eligibility') }, '投票资格'),
      ]),
      this.tab === 'houses' ? this.housesPane() : null,
      this.tab === 'invites' ? this.invitesPane() : null,
      this.tab === 'settings' ? this.settingsPane() : null,
      this.tab === 'eligibility' ? this.eligibilityPane() : null,
    ]);
  }
}

app.initializers.add('leungking-residences-admin', () => {
  (app as any).registry.for('leungking-residences').registerPage(ResidencesAdminPage);
});
