import { describe, expect, it } from 'vitest'
import { findTreeNode, groupTreeByType, listToTree, matchEnum, treeExpandPlan } from '../tree'

describe('matchEnum', () => {
  it('空条件放行', () => {
    expect(matchEnum(1, '')).toBe(true)
  })

  it('按逗号串匹配（数字也转成字符串比较）', () => {
    expect(matchEnum(1, '1,2')).toBe(true)
    expect(matchEnum(3, '1,2')).toBe(false)
  })
})

describe('findTreeNode', () => {
  const tree = [{ id: 1, children: [{ id: 11 }, { id: 12, children: [{ id: 121 }] }] }, { id: 2 }]

  it('命中自身', () => {
    expect(findTreeNode(tree, (node) => node.id === 1)?.id).toBe(1)
  })

  it('命中深层子孙', () => {
    expect(findTreeNode(tree, (node) => node.id === 121)?.id).toBe(121)
  })

  it('未命中返回 null', () => {
    expect(findTreeNode(tree, (node) => node.id === 999)).toBeNull()
  })
})

describe('treeExpandPlan', () => {
  interface Node {
    id: number
    type: number
    children?: Node[]
  }

  const tree: Node[] = [
    {
      id: 1,
      type: 1,
      children: [
        {
          id: 11,
          type: 2,
          children: [
            { id: 111, type: 3 },
            { id: 112, type: 3 },
          ],
        },
      ],
    },
    { id: 2, type: 2 },
  ]

  it('只列出带子节点的行，叶子节点不进计划', () => {
    const plan = treeExpandPlan(tree, () => true)
    expect(plan.map((item) => item.row.id)).toEqual([1, 11])
  })

  it('按行判断展开状态', () => {
    const plan = treeExpandPlan(tree, (node) => node.type === 1)
    expect(plan.map((item) => [item.row.id, item.expanded])).toEqual([
      [1, true],
      [11, false],
    ])
  })

  it('空数组返回空计划', () => {
    expect(treeExpandPlan([] as Node[], () => true)).toEqual([])
  })
})

describe('groupTreeByType', () => {
  interface Node {
    id: number
    type: number
    children?: Node[]
  }

  const group = (parent: Node, children: Node[]): Node => ({
    id: -parent.id,
    type: 9,
    children,
  })

  it('混装节点：按钮收进伪分组，菜单保持原顺序在前', () => {
    const tree: Node[] = [
      {
        id: 10,
        type: 1,
        children: [
          { id: 131, type: 3 },
          { id: 11, type: 2 },
          { id: 132, type: 3 },
          { id: 12, type: 2 },
        ],
      },
    ]

    const result = groupTreeByType(tree, 3, group)
    expect(result[0].children?.map((child) => child.id)).toEqual([11, 12, -10])
    expect(result[0].children?.[2].children?.map((child) => child.id)).toEqual([131, 132])
  })

  it('子节点全是按钮：不额外包一层', () => {
    const tree: Node[] = [{ id: 2, type: 2, children: [{ id: 21, type: 3 }] }]

    expect(groupTreeByType(tree, 3, group)).toEqual(tree)
  })

  it('没有要收拢的子节点：原样（含深层递归）', () => {
    const tree: Node[] = [
      { id: 1, type: 1, children: [{ id: 2, type: 2, children: [{ id: 21, type: 3 }] }] },
      { id: 3, type: 2 },
    ]

    expect(groupTreeByType(tree, 3, group)).toEqual(tree)
  })

  it('深层混装同样收拢', () => {
    const tree: Node[] = [
      {
        id: 1,
        type: 1,
        children: [
          {
            id: 2,
            type: 1,
            children: [
              { id: 21, type: 3 },
              { id: 22, type: 2 },
            ],
          },
        ],
      },
    ]

    const result = groupTreeByType(tree, 3, group)
    expect(result[0].children?.[0].children?.map((child) => child.id)).toEqual([22, -2])
  })
})

describe('listToTree', () => {
  it('按 parent_id 组装，父在前子在后或乱序都不影响', () => {
    const flat = [
      { id: 2, parent_id: 1, name: '子级B' },
      { id: 1, parent_id: 0, name: '根' },
      { id: 3, parent_id: 1, name: '子级C' },
    ]
    const tree = listToTree(flat)

    expect(tree).toHaveLength(1)
    expect(tree[0].id).toBe(1)
    const children = (tree[0] as unknown as { children: { id: number }[] }).children
    expect(children.map((n) => n.id)).toEqual([2, 3])
  })

  it('父节点不存在的记录提升为根节点（不静默丢失）', () => {
    const flat = [
      { id: 1, parent_id: 0 },
      { id: 9, parent_id: 404 },
    ]
    const tree = listToTree(flat)

    expect(tree.map((n) => n.id)).toEqual([1, 9])
  })

  it('支持自定义字段名', () => {
    const flat = [
      { key: 'a', pid: null },
      { key: 'b', pid: 'a' },
    ]
    const tree = listToTree(flat, 'key', 'pid', 'items')

    expect(tree).toHaveLength(1)
    const items = (tree[0] as unknown as { items: { key: string }[] }).items
    expect(items[0].key).toBe('b')
  })
})
