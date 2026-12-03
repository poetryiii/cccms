/** 枚举多选匹配：空条件放行，否则按逗号串匹配 */
export function matchEnum(value: unknown, raw: string): boolean {
  return raw === '' || raw.split(',').includes(String(value))
}

/**
 * 深度优先查找第一个命中的节点（含自身与子孙）。
 *
 * 抽出来的原因：`cccms/dept` 的 `findNode` 与 `composables/useCategoryTree` 的 `findCategory`
 * 是逐行相同的递归，`role`、`menu` 页也有同构实现 —— 复制出去的版本迟早会出现
 * 「一个地方支持 id 字符串、另一个只支持数字」这类分叉。
 */
export function findTreeNode<T extends { children?: T[] }>(nodes: T[], match: (node: T) => boolean): T | null {
  for (const node of nodes) {
    if (match(node)) {
      return node
    }
    if (node.children?.length) {
      const hit = findTreeNode(node.children, match)
      if (hit) {
        return hit
      }
    }
  }
  return null
}

/**
 * 树形过滤：命中节点整棵子树原样保留；未命中但子孙命中的节点保留自身，children 换成过滤结果。
 */
export function filterTree<T extends { children?: T[] }>(nodes: T[], match: (node: T) => boolean): T[] {
  const out: T[] = []
  for (const node of nodes) {
    if (match(node)) {
      out.push(node)
      continue
    }
    const children = node.children?.length ? filterTree(node.children, match) : []
    if (children.length) {
      out.push({ ...node, children })
    }
  }
  return out
}

/**
 * 树表「默认展开计划」：列出所有**带子节点**的行，以及它们应有的展开状态。
 *
 * 用途：`el-table` 的 `default-expand-all` 只有全开 / 全关两档。菜单页要「目录展开、
 * 菜单收起（按钮不露出来）」这种按行判断的默认态，只能在首次渲染后逐行
 * `toggleRowExpansion`。叶子节点（按钮）没有展开态，不进计划。
 */
export function treeExpandPlan<T extends { children?: T[] }>(
  nodes: T[],
  expand: (node: T) => boolean,
): Array<{ row: T; expanded: boolean }> {
  const plan: Array<{ row: T; expanded: boolean }> = []
  const walk = (list: T[]): void => {
    for (const node of list) {
      if (node.children?.length) {
        plan.push({ row: node, expanded: expand(node) })
        walk(node.children)
      }
    }
  }
  walk(nodes)
  return plan
}

/**
 * 按子节点类型做「分组收拢」：某节点的子节点里**同时**存在 `type` 与其它类型时，
 * 把 `type` 那批子节点收进 `makeGroup` 造出来的伪分组（其余子节点保持原顺序在前）。
 *
 * 用途：`el-table` 的树表没法「只展开一半」—— 一行展开，`children` 全露出来。
 * 菜单管理页里 `系统设置` 这类目录下既有菜单、又挂着全局按钮，想要「默认展开到菜单
 * 但按钮不露出」，只能把按钮单独收进一个默认收起的分组。
 *
 * 全部子节点都是 `type` 时不包一层（父节点自己就是容器，再包只是多一次点击）。
 */
export function groupTreeByType<T extends { type: number; children?: T[] }>(
  nodes: T[],
  type: number,
  makeGroup: (parent: T, children: T[]) => T,
): T[] {
  return nodes.map((node) => {
    const children = node.children ?? []
    if (!children.length) {
      return node
    }
    const matched = children.filter((child) => child.type === type)
    const others = children.filter((child) => child.type !== type)
    if (!others.length) {
      return node
    }
    const rest = groupTreeByType(others, type, makeGroup)

    return { ...node, children: matched.length ? [...rest, makeGroup(node, matched)] : rest }
  })
}

/**
 * 扁平数组 → 树（两趟建表，字段名可配）。
 *
 * 现状：后端部门 / 分类 / 菜单接口都直接返回树，所以这里暂时没有调用方，
 * 属于「下次接入扁平接口时不用再写一遍」的储备。写它是因为几乎每个后台项目
 * 最终都会遇到一个只返回 `parent_id` 的接口，而现场手写的那版通常漏掉
 * 「父节点不在本页 → 变成孤儿节点」的处理。
 *
 * 孤儿节点（父 id 找不到）会被提升为根节点，避免整条分支静默消失。
 */
export function listToTree<T extends Record<string, unknown>>(
  items: T[],
  id = 'id',
  parentId = 'parent_id',
  childrenKey = 'children',
): T[] {
  const map = new Map<unknown, T>()
  for (const item of items) {
    map.set(item[id], { ...item, [childrenKey]: [] } as T)
  }

  const roots: T[] = []
  for (const item of items) {
    const node = map.get(item[id]) as T
    const parent = map.get(item[parentId])
    const children = (parent?.[childrenKey] ?? null) as T[] | null
    if (children) {
      children.push(node)
    } else {
      roots.push(node)
    }
  }
  return roots
}
