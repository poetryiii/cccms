import { describe, expect, it } from 'vitest'
import type { MenuNode } from '@/api/types'
import { buildModuleGroups, moduleState, nodeTier, tierKeys, type ModuleGroup } from '../roleTier'

/** 造菜单节点：type 0=目录 1=菜单 2=按钮 */
const node = (slug: string, type: number, title = slug, children?: MenuNode[]): MenuNode =>
  ({ node: slug, type, title, children }) as MenuNode

describe('nodeTier', () => {
  it('查看类动作算只读', () => {
    expect(nodeTier('cccms:user:index')).toBe('read')
    expect(nodeTier('cccms:user:read')).toBe('read')
    expect(nodeTier('cccms:user:permissions')).toBe('read')
    expect(nodeTier('cccms:role:compare')).toBe('read')
    // grant_log 的末段是 log：授权流水是「看」而不是「改」
    expect(nodeTier('cccms:role:grant_log')).toBe('read')
    // 名词型列表接口没有动词可用，按只读处理（列名 / 记录 / 候选）
    expect(nodeTier('cccms:user:records')).toBe('read')
    expect(nodeTier('cccms:role:member_candidate')).toBe('read')
  })

  it('日常写操作算可改', () => {
    expect(nodeTier('cccms:role:save')).toBe('write')
    expect(nodeTier('cccms:role:member_add')).toBe('write')
    expect(nodeTier('cccms:role:resource_save')).toBe('write')
    expect(nodeTier('cccms:menu:node_sync')).toBe('write')
  })

  it('导出/下载不算只读：数据被带走，不随观察员一起发', () => {
    expect(nodeTier('cccms:log:export')).toBe('write')
    expect(nodeTier('cccms:backup:download')).toBe('write')
  })

  it('删除/回收/执行类算全管，组合动作也认得出', () => {
    expect(nodeTier('cccms:role:delete')).toBe('manage')
    expect(nodeTier('cccms:role:member_remove')).toBe('manage')
    expect(nodeTier('cccms:user:force_delete')).toBe('manage')
    expect(nodeTier('cccms:user:reset_password')).toBe('manage')
    expect(nodeTier('cccms:backup:restore')).toBe('manage')
    expect(nodeTier('cccms:terminal:run')).toBe('manage')
    expect(nodeTier('cccms:user:kick')).toBe('manage')
  })

  it('未知动作落到可改（认不出不代表危险，但也不给只读的宽松）', () => {
    expect(nodeTier('cccms:foo:frobnicate')).toBe('write')
    expect(nodeTier('')).toBe('write')
  })
})

describe('buildModuleGroups', () => {
  const tree: MenuNode[] = [
    node('cccms', 0, '系统', [
      node('cccms:user', 1, '用户管理', [
        node('cccms:user:index', 2, '列表'),
        node('cccms:user:save', 2, '新增'),
        node('cccms:user:delete', 2, '删除'),
      ]),
      node('cccms:role', 1, '角色管理'),
    ]),
    node('cccms:config', 1, '参数配置', [node('cccms:config:save', 2, '保存')]),
  ]

  it('模块 = 菜单节点：目录不下钻成组，菜单即使没有按钮也成组', () => {
    const groups = buildModuleGroups(tree)

    expect(groups.map((group) => group.key)).toEqual(['cccms:user', 'cccms:role', 'cccms:config'])
    expect(groups[1].read).toEqual([])
    expect(groups[1].write).toEqual([])
    expect(groups[1].manage).toEqual([])
  })

  it('按钮按档位分组', () => {
    const [user] = buildModuleGroups(tree)

    expect(user.read).toEqual(['cccms:user:index'])
    expect(user.write).toEqual(['cccms:user:save'])
    expect(user.manage).toEqual(['cccms:user:delete'])
  })

  it('目录自带按钮时单独成组，不和子模块混在一起', () => {
    const groups = buildModuleGroups([
      node('cccms', 0, '系统', [node('cccms:sync', 2, '同步'), node('cccms:user', 1, '用户管理')]),
    ])

    expect(groups.map((group) => group.key)).toEqual(['cccms', 'cccms:user'])
    expect(groups[0].write).toEqual(['cccms:sync'])
  })
})

describe('tierKeys', () => {
  const group: ModuleGroup = {
    key: 'cccms:user',
    menu: 'cccms:user',
    title: '用户管理',
    read: ['cccms:user:index'],
    write: ['cccms:user:save'],
    manage: ['cccms:user:delete'],
  }

  it('档位向上累加', () => {
    expect(tierKeys(group, 'read')).toEqual(['cccms:user:index'])
    expect(tierKeys(group, 'write')).toEqual(['cccms:user:index', 'cccms:user:save'])
    expect(tierKeys(group, 'manage')).toEqual(['cccms:user:index', 'cccms:user:save', 'cccms:user:delete'])
  })
})

describe('moduleState', () => {
  const group: ModuleGroup = {
    key: 'cccms:user',
    menu: 'cccms:user',
    title: '用户管理',
    read: ['cccms:user:index'],
    write: ['cccms:user:save'],
    manage: ['cccms:user:delete'],
  }

  const state = (...keys: string[]) => moduleState(group, new Set(keys))

  it('没勾任何节点', () => {
    expect(state()).toBe('')
  })

  it('只勾了菜单：进得去但按不到按钮，属于自定义而不是只读', () => {
    expect(state('cccms:user')).toBe('custom')
  })

  it('勾到某一档时能认出来', () => {
    expect(state('cccms:user', 'cccms:user:index')).toBe('read')
    expect(state('cccms:user', 'cccms:user:index', 'cccms:user:save')).toBe('write')
    expect(state('cccms:user', 'cccms:user:index', 'cccms:user:save', 'cccms:user:delete')).toBe('manage')
  })

  it('高档位缺一个就不是高档位', () => {
    expect(state('cccms:user', 'cccms:user:index', 'cccms:user:delete')).toBe('custom')
  })

  it('菜单被取消勾选时，按钮再多也进不去', () => {
    expect(state('cccms:user:index')).toBe('custom')
  })

  it('没有按钮的模块只看菜单', () => {
    const empty: ModuleGroup = { ...group, read: [], write: [], manage: [] }

    expect(moduleState(empty, new Set(['cccms:user']))).toBe('read')
    expect(moduleState(empty, new Set())).toBe('')
  })
})
