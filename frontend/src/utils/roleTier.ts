/**
 * 角色授权：把「一个模块下的按钮」归成三档（只读 / 可改 / 全管）。
 *
 * 授权仍然按最细的节点存（`sys_role_node` 一条不少），这里只决定
 * **点一下档位要顺手勾哪些框** —— 250 个平铺勾选框靠这个从"逐个数"变成"选档位"，
 * 特殊需求再展开按钮树单独微调。
 *
 * 分类靠节点 slug 的动作后缀（`cccms:user:index` → `index`），因此：
 *   - 顺序固定为 **危险词 → 只读词 → 其余算「可改」**，危险词一定落在最高档；
 *   - 只读是白名单，认不出的动作不会被算进只读（宁可让管理员多点一次）；
 *   - 导出 / 下载刻意归「可改」：它们不改数据，但会把数据带走，
 *     不该随"只读观察员"一起发出去。
 */
import type { MenuNode } from '@/api/types'

export type NodeTier = 'read' | 'write' | 'manage'

/** 模块当前处在哪一档（custom = 勾了一部分，需要展开按钮树看） */
export type ModuleState = '' | NodeTier | 'custom'

export interface ModuleGroup {
  /** 模块菜单节点 slug（同一棵树里唯一） */
  key: string
  title: string
  /** 模块菜单节点本身：任何档位都要它，否则页面进不去 */
  menu: string
  /** 各档位需要额外勾上的按钮节点（不含 menu） */
  read: string[]
  write: string[]
  manage: string[]
}

/** 危险动作：只有「全管」档会勾上 */
const MANAGE_ACTIONS = new Set([
  'delete',
  'remove',
  'force',
  'restore',
  'clear',
  'revoke',
  'run',
  'execute',
  'upgrade',
  'rollback',
  'truncate',
  'purge',
  'uninstall',
  'deploy',
  'reset',
  'ack',
  'cancel',
  'kill',
  'kick',
  'stop',
])

/** 只读动作：纯查看，不改数据也不带走数据 */
const READ_ACTIONS = new Set([
  'index',
  'list',
  'read',
  'detail',
  'view',
  'info',
  'options',
  'tree',
  'candidates',
  'users',
  'members',
  'logs',
  'log',
  'chart',
  'stats',
  'summary',
  'preview',
  'print',
  'compare',
  'health',
  'permissions',
  'groups',
  'nodes',
  'search',
  'check',
  // 名词型列表接口（列名 / 标签 / 分类 / 报表 …）：只读，但没有上面的动词可用
  'accounts',
  'categories',
  'category',
  'tags',
  'types',
  'paths',
  'targets',
  'devices',
  'columns',
  'tables',
  'items',
  'records',
  'history',
  'report',
  'metrics',
  'trend',
  'session',
  'hierarchy',
  'candidate',
])

/**
 * 单个节点的档位。
 *
 * 末段按 `_` 再切，`force_delete` / `reset_password` / `member_remove` 这类
 * 组合动作不会被当成普通动作漏到「可改」档。
 */
export function nodeTier(slug: string): NodeTier {
  const action = String(slug).split(':').pop() ?? ''
  const words = action.split('_')

  if (words.some((word) => MANAGE_ACTIONS.has(word))) {
    return 'manage'
  }
  if (READ_ACTIONS.has(action) || words.some((word) => READ_ACTIONS.has(word))) {
    return 'read'
  }

  // 其余（含 save / update / import / export 与未知动作）都算「可改」：
  // 认不出来不代表危险，但也不该享受只读的宽松
  return 'write'
}

/**
 * 从菜单树里切出模块分组。
 *
 * 模块 = 菜单节点（type 1）；它下面的按钮（type 2）归这个模块。
 * 目录（type 0）本身不是模块，直接下钻 —— 否则「平台管理」这种目录
 * 会把下面所有模块的按钮吞成一组，档位一按就全站生效。
 */
export function buildModuleGroups(nodes: MenuNode[]): ModuleGroup[] {
  const groups: ModuleGroup[] = []

  const walk = (items: MenuNode[]): void => {
    for (const item of items) {
      const children = item.children ?? []
      const buttons = children.filter((child) => child.type === 2)
      const subMenus = children.filter((child) => child.type !== 2)

      // 有按钮的目录也单独成组（少见但存在）：只对它自己的按钮负责
      if (item.type !== 2 && (item.type === 1 || buttons.length > 0) && item.node) {
        const group: ModuleGroup = {
          key: String(item.node),
          title: item.title || String(item.node),
          menu: String(item.node),
          read: [],
          write: [],
          manage: [],
        }

        for (const button of buttons) {
          const node = String(button.node ?? '')
          if (!node) {
            continue
          }
          group[nodeTier(node)].push(node)
        }

        groups.push(group)
      }

      if (subMenus.length > 0) {
        walk(subMenus)
      }
    }
  }

  walk(nodes)

  return groups
}

/** 某档位要勾的节点（不含模块菜单本身） */
export function tierKeys(group: ModuleGroup, tier: NodeTier): string[] {
  if (tier === 'read') {
    return [...group.read]
  }
  if (tier === 'write') {
    return [...group.read, ...group.write]
  }

  return [...group.read, ...group.write, ...group.manage]
}

/**
 * 模块当前状态：**恰好等于**某一档才算那一档，其余都是 custom。
 *
 * 不能只判「含不含高档位节点」：勾了「删除 + 列表」却不是「编辑」，
 * 既不是全管也不是只读，报成其中任何一档都会让人以为自己点对了。
 *
 * 从窄到宽匹配，这样「没有危险按钮的模块」按可改勾完，显示的是可改而不是全管。
 */
export function moduleState(group: ModuleGroup, checked: ReadonlySet<string>): ModuleState {
  const buttons = [...group.read, ...group.write, ...group.manage]
  const anyChecked = buttons.some((node) => checked.has(node))

  // 菜单没勾 = 页面进不去，档位没有意义
  if (!checked.has(group.menu)) {
    return anyChecked ? 'custom' : ''
  }

  // 恰好等于某一档 = 该档的节点全勾上，且档位之外的按钮一个都没勾
  const matches = (keys: string[]): boolean =>
    keys.every((node) => checked.has(node)) && !buttons.some((node) => !keys.includes(node) && checked.has(node))

  if (matches(group.read)) {
    return 'read'
  }
  if (matches([...group.read, ...group.write])) {
    return 'write'
  }
  if (matches(buttons)) {
    return 'manage'
  }

  // 菜单在、按钮只勾了一部分：既不是某一档，也不是「没授权」
  return 'custom'
}
