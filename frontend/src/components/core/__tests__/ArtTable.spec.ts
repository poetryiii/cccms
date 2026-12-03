import { describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import ElementPlus from 'element-plus'
import { i18n } from '@/locales'
import ArtTable from '../ArtTable.vue'
import ArtTableToolbar from '../art-table/ArtTableToolbar.vue'
import ArtTableSearch from '../art-table/ArtTableSearch.vue'
import type { ArtTableColumn } from '@/types/table'

/**
 * 外壳契约测试（真实挂载，不用替身）。
 *
 * 拆分后最容易悄悄坏掉的是**对外契约**：页面插槽还通不通、formatter 还生效不生效、
 * 工具栏事件还抛不抛得出来、没有筛选列时会不会多出一张空搜索卡。
 * 这些都只有整表挂起来才测得到，所以这里用真实的 Element Plus 渲染一遍。
 *
 * `v-auth` 是 `main.ts` 里全局注册的指令，单测环境要自己补一个空实现，
 * 否则会刷 "Failed to resolve directive: auth"。
 */
const router = createRouter({
  history: createMemoryHistory(),
  routes: [{ path: '/', component: { template: '<div />' } }],
})

const columns: ArtTableColumn[] = [
  { prop: 'id', label: 'ID', width: 80 },
  { prop: 'name', label: 'Name', filter: { type: 'text' } },
  { prop: 'amount', label: 'Amount', formatter: (_row, _column, value) => `¥${String(value)}` },
  { prop: 'status', label: 'Status', slot: 'status' },
  { prop: 'action', label: 'Action', slot: 'action', fixed: 'right', width: 120 },
]

const data = [
  { id: 1, name: 'alpha', amount: 12, status: 1 },
  { id: 2, name: 'beta', amount: 34, status: 0 },
]

async function boot(options: { columns?: ArtTableColumn[]; slots?: Record<string, string> } = {}) {
  await router.push('/')
  await router.isReady()

  const wrapper = mount(ArtTable, {
    props: { columns: options.columns ?? columns, data, total: 2, height: 'auto' },
    global: {
      plugins: [ElementPlus, i18n, router],
      directives: { auth: {} },
    },
    slots: options.slots ?? {},
    attachTo: document.body,
  })

  await flushPromises()

  return wrapper
}

describe('ArtTable 外壳契约', () => {
  it('渲染数据行、页面插槽与 formatter 列', async () => {
    const wrapper = await boot({
      slots: {
        status: `<template #status="{ row }"><b class="st">S{{ row.status }}</b></template>`,
        action: `<template #action="{ row }"><button class="act">E{{ row.id }}</button></template>`,
        toolbar: `<template #toolbar><button class="tb">NEW</button></template>`,
      },
    })

    const text = wrapper.text()
    expect(text).toContain('alpha')
    // formatter 仍然走 el-table 自己的渲染路径（这类列不接管单元格）
    expect(text).toContain('¥12')
    // 页面通过 slot 自绘的列，值与行都原样传回
    expect(wrapper.findAll('.st').map((node) => node.text())).toEqual(['S1', 'S0'])
    expect(wrapper.findAll('.act').map((node) => node.text())).toEqual(['E1', 'E2'])
    // #toolbar 透传
    expect(wrapper.find('.tb').exists()).toBe(true)

    wrapper.unmount()
  })

  it('有 filter 列时渲染搜索卡，刷新按钮把 refresh 抛给页面', async () => {
    const wrapper = await boot()

    expect(wrapper.findComponent(ArtTableSearch).find('.art-table-search').exists()).toBe(true)
    expect(wrapper.find('.art-table-pager').exists()).toBe(true)

    wrapper.findComponent(ArtTableToolbar).vm.$emit('refresh')
    expect(wrapper.emitted('refresh')).toHaveLength(1)

    wrapper.unmount()
  })

  it('既没有 filter 列、页面也没给 #search-extra 时不渲染空搜索卡', async () => {
    const wrapper = await boot({
      columns: [
        { prop: 'id', label: 'ID', width: 80 },
        { prop: 'name', label: 'Name' },
      ],
    })

    expect(wrapper.find('.art-table-search').exists()).toBe(false)

    wrapper.unmount()
  })
})
