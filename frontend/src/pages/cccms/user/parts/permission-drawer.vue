<!--
  用户「权限来源」抽屉。

  回答的是排障时最常问的一句话：**这个人为什么有这条权限？**

  后端把有效权限拆到「每个角色自己那一份」的粒度（直接角色 + 沿父角色上溯的继承），
  所以这里能同时展示两层信息：
    · 这个人的权限由哪几个角色构成，哪些是直接给的、哪些是继承来的；
    · 每个权限点具体由哪个角色提供（一个点可能被多个角色同时覆盖）。

  按菜单分组而不是平铺 250 行：人找权限时脑子里是「用户管理」而不是某个 slug。
-->
<template>
  <el-drawer
    :model-value="open"
    :title="t('cccms.user.permTitle', { name: username })"
    :size="panelSize"
    :direction="drawerDirection"
    destroy-on-close
    @update:model-value="(value: boolean) => emit('update:open', value)"
  >
    <div v-loading="loading" class="perm-wrap">
      <template v-if="profile">
        <div class="perm-section-title">
          {{ t('cccms.user.permRoles') }}
          <span class="perm-total">{{ t('cccms.user.permTotal', { count: profile.total }) }}</span>
        </div>

        <div class="perm-roles">
          <div v-for="role in profile.roles" :key="role.id" class="perm-role">
            <span class="perm-role-name">{{ role.name }}</span>
            <el-tag size="small" :type="role.source === 'direct' ? 'primary' : 'info'">
              {{ role.source === 'direct' ? t('cccms.user.permDirect') : t('cccms.user.permInherited') }}
            </el-tag>
            <span v-if="role.via" class="perm-muted">{{ t('cccms.user.permVia', { role: role.via }) }}</span>
            <el-tag v-if="role.is_readonly" size="small" type="warning">
              {{ t('cccms.user.permReadonly') }}
            </el-tag>
            <span class="perm-muted">{{ scopeText(role.data_scope) }}</span>
            <span class="perm-muted">{{ t('cccms.user.permNodeCount', { count: role.node_count }) }}</span>
          </div>
          <el-empty v-if="!profile.roles.length" :description="t('cccms.user.permEmpty')" :image-size="60" />
        </div>

        <el-input v-model="keyword" class="perm-search" clearable :placeholder="t('cccms.user.permSearch')">
          <template #prefix><i class="ri-search-line" /></template>
        </el-input>

        <el-collapse v-if="groups.length" v-model="activeNames">
          <el-collapse-item v-for="group in groups" :key="group.key" :name="group.key">
            <template #title>
              <span class="perm-group-title">{{ group.title }}</span>
              <span class="perm-muted">{{ group.nodes.length }}</span>
            </template>

            <div v-for="node in group.nodes" :key="node.node" class="perm-node">
              <span class="perm-node-title">
                {{ node.title }}
                <!-- 高危权限点：点开就知道「这条权限意味着什么」 -->
                <el-tooltip v-if="node.hint" :content="node.hint" placement="top">
                  <i class="ri-question-line perm-hint" />
                </el-tooltip>
              </span>
              <span class="perm-node-from">
                <span class="perm-muted">{{ t('cccms.user.permFrom') }}</span>
                <template v-for="(provider, index) in node.providers" :key="provider.role_id">
                  <span v-if="index > 0" class="perm-muted">、</span>
                  <span>{{ provider.role_name }}</span>
                  <el-tag v-if="provider.source === 'inherited'" size="small" type="info" class="perm-node-tag">
                    {{ t('cccms.user.permInherited') }}
                  </el-tag>
                </template>
              </span>
            </div>
          </el-collapse-item>
        </el-collapse>

        <el-empty v-else :description="t('cccms.user.permNoMatch')" :image-size="60" />
      </template>
    </div>

    <!--
      一键回收：离职 / 调岗时最需要的那一下。做在抽屉底部而不是行内按钮上，
      是因为要先看清「这个人现在到底有哪些直接角色」，再决定收。
    -->
    <template #footer>
      <div class="perm-footer">
        <span class="perm-muted perm-footer-tip">{{ t('cccms.user.revokeTip') }}</span>
        <el-button
          v-auth="'cccms:user:revoke_roles'"
          type="danger"
          plain
          :loading="revoking"
          :disabled="directRoles.length === 0"
          @click="revokeAll"
        >
          {{ t('cccms.user.revokeAll') }}
        </el-button>
      </div>
    </template>
  </el-drawer>
</template>

<script setup lang="ts">
defineOptions({ name: 'cccms:user:permission-drawer' })

import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ElMessage, ElMessageBox } from 'element-plus'
import { useBreakpoint } from '@/composables/useBreakpoint'
import { userPermissions, userRevokeRoles, type UserPermissionNode, type UserPermissionProfile } from '@/api/user'

const props = defineProps<{
  open: boolean
  userId: number
  username: string
}>()

const emit = defineEmits<{ 'update:open': [boolean]; revoked: [] }>()

const { t } = useI18n({ useScope: 'global' })

const { drawerSize, drawerDirection } = useBreakpoint()
const panelSize = drawerSize('680px')

const loading = ref(false)
const profile = ref<UserPermissionProfile | null>(null)
const keyword = ref('')
const activeNames = ref<string[]>([])

interface NodeGroup {
  key: string
  title: string
  nodes: UserPermissionNode[]
}

/**
 * 按归属菜单分组，并在分组内做关键字过滤。
 *
 * 关键字同时匹配「权限点标题 / 节点 slug / 菜单标题」——
 * 有人记得中文名，有人手里只有接口报错里的 slug。
 */
const groups = computed<NodeGroup[]>(() => {
  const keywordText = keyword.value.trim().toLowerCase()
  const nodes = (profile.value?.nodes ?? []).filter((node) => {
    if (keywordText === '') {
      return true
    }

    return [node.title, node.node, node.menu_title].some((text) => text.toLowerCase().includes(keywordText))
  })

  const map = new Map<string, NodeGroup>()
  for (const node of nodes) {
    // 节点本身就是一级时没有父级，单独成组，避免落进空标题
    const key = node.menu === '' ? node.node : node.menu
    const title = node.menu === '' ? node.title : node.menu_title || node.menu

    const group = map.get(key)
    if (group) {
      group.nodes.push(node)
    } else {
      map.set(key, { key, title, nodes: [node] })
    }
  }

  return [...map.values()]
})

/** 分组变化（首次加载、改了关键字）时全部展开，省一次点击 */
watch(
  groups,
  (list) => {
    activeNames.value = list.map((group) => group.key)
  },
  { immediate: true },
)

watch(
  () => props.open,
  async (open) => {
    if (!open) {
      return
    }

    keyword.value = ''
    loading.value = true
    try {
      profile.value = await userPermissions(props.userId)
    } finally {
      loading.value = false
    }
  },
)

/** 与角色页同一套档位文案，不另造一套说法 */
function scopeText(scope: number): string {
  const map: Record<number, string> = {
    1: t('cccms.role.scopeAll'),
    2: t('cccms.role.scopeDeptAndBelow'),
    3: t('cccms.role.scopeDept'),
    4: t('cccms.role.scopeSelf'),
    5: t('cccms.role.scopeCustomShort'),
  }

  return map[scope] ?? ''
}

/* ---- 一键回收 ---- */

const revoking = ref(false)

/** 只有「直接给的角色」会被收回；继承来的由父角色提供，扯不到这一层 */
const directRoles = computed(() => (profile.value?.roles ?? []).filter((role) => role.source === 'direct'))

/**
 * 回收前把要收回的角色名列出来。
 *
 * 只写「将收回 N 个角色」不够 —— 管理员需要确认这份名单里没有「他之所以还能登录」的那个角色。
 */
async function revokeAll(): Promise<void> {
  const roles = directRoles.value
  if (roles.length === 0) {
    return
  }

  try {
    await ElMessageBox.confirm(
      t('cccms.user.revokeConfirm', {
        count: roles.length,
        roles: roles.map((role) => role.name).join('、'),
      }),
      t('core.common.tip'),
      { type: 'warning', confirmButtonText: t('cccms.user.revokeAll') },
    )
  } catch {
    return
  }

  revoking.value = true
  try {
    const result = await userRevokeRoles(props.userId)
    ElMessage.success(
      result.revoked === 0 ? t('cccms.user.revokeNone') : t('cccms.user.revokeSuccess', { count: result.revoked }),
    )
    // 列表里的「角色」列要跟着变；抽屉自身也重新拉一次，让人看到已清空
    emit('revoked')
    profile.value = await userPermissions(props.userId)
  } finally {
    revoking.value = false
  }
}
</script>

<style scoped>
.perm-wrap {
  /* 抽屉内容自己要能撑满，否则 loading 遮罩只盖住一小块 */
  min-height: 200px;
}

.perm-section-title {
  display: flex;
  align-items: baseline;
  gap: 8px;
  margin-bottom: 8px;
  font-size: 13px;
  font-weight: 600;
}

.perm-total {
  font-weight: 400;
  color: var(--art-text-gray-500);
}

.perm-roles {
  margin-bottom: 16px;
  padding: 8px 12px;
  background: var(--art-main-bg-color);
  border-radius: calc(var(--custom-radius) / 2 + 2px);
}

.perm-role {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  padding: 6px 0;
  font-size: 13px;
}

.perm-role + .perm-role {
  border-top: 1px dashed var(--art-card-border);
}

.perm-role-name {
  font-weight: 600;
}

.perm-muted {
  font-size: 12px;
  color: var(--art-text-gray-500);
}

.perm-search {
  margin-bottom: 8px;
}

.perm-group-title {
  margin-right: 8px;
  font-weight: 600;
}

.perm-node {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  padding: 5px 0;
  font-size: 13px;
}

.perm-node + .perm-node {
  border-top: 1px dashed var(--art-card-border);
}

.perm-node-title {
  min-width: 140px;
}

.perm-hint {
  margin-left: 4px;
  color: var(--art-warning, #e6a23c);
  cursor: help;
}

.perm-node-from {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  align-items: center;
}

.perm-node-tag {
  margin-left: 2px;
}

.perm-footer {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
}

.perm-footer-tip {
  flex: 1;
  min-width: 180px;
}
</style>
