import instance, { http, type ListRequestConfig } from './request'
import type { PageResult } from './types'

export interface FileRow {
  id: number
  original_name: string
  name: string
  path: string
  url: string
  ext: string
  mime: string
  size: number
  /** 所属分类（0 = 未分类） */
  category_id?: number
  /** 后台补的分类名，避免前端再查一次 */
  category_name?: string
  create_time: string
  /** 是否图片（由后台 upload.image_ext 配置推导） */
  is_image?: boolean
  /** 是否视频（后端按 MediaProcessor::VIDEO_EXT 推导） */
  is_video?: boolean
  /** 是否 PDF（后端按扩展名推导，前端据此用 iframe 内嵌预览） */
  is_pdf?: boolean
  /**
   * 视频封面地址（`cover_path` 按当前存储驱动实时生成）。
   *
   * 空串 = 这条视频没有封面（上传时 ffmpeg 不可用 / 截帧失败），前端退回文件图标，
   * **不要**拿 `url` 顶替（`<img>` 加载 mp4 只会得到裂图）。
   */
  cover_url?: string
  /**
   * 图片缩略图地址（`thumb_path` 按当前存储驱动实时生成）。
   *
   * 空串 = 没有缩略图（源图本来就不大 / ffmpeg 不可用），前端回退到 `url`。
   * 列表里优先用它，避免一页 20 张大图直接拉原图。
   */
  thumb_url?: string
  /** 音视频时长（秒，0 = 未探测到） */
  duration?: number
  /** 1 = 公开（直链可匿名访问）；0 = 私有（直链 403，需经 /file/download 读取） */
  is_public?: number
}

export function fileList(params: Record<string, unknown>, config?: ListRequestConfig) {
  return http.get<PageResult<FileRow>>('/file', params, config)
}

export function fileDelete(id: number) {
  return http.del<null>(`/file/${id}`)
}

/** 批量移动到分类（categoryId <= 0 表示移出分类） */
export function fileMove(ids: number[], categoryId: number) {
  return http.post<{ count: number }>('/file/actions/move', { ids, category_id: categoryId })
}

/** 单个附件的「公开」状态：关闭后直链立即失效（后端 StorageGuard 返回 403） */
export function fileSetPublic(id: number, isPublic: boolean) {
  return http.post<null>('/file/public', { id, is_public: isPublic })
}

/**
 * 私有附件取 blob URL。
 *
 * `<img src>` / `iframe src` 带不了 `Authorization` 头，而私有附件的直链会被 403 ——
 * 只能先带 token 把字节取回来，再交给浏览器渲染。调用方负责 `URL.revokeObjectURL`。
 */
export async function fileBlobUrl(id: number): Promise<string> {
  const response = (await instance.get('/file/download', {
    params: { id, raw: 1 },
    responseType: 'blob',
  })) as unknown as { data: Blob }

  return URL.createObjectURL(response.data)
}

// ?? 而非 ||：空串是合法值（生产无前缀），用 || 会退化成 //file。
// 兜底与 request.ts 的 baseURL 同一口径（/api/v1）：模板漏配时不能打到无版本前缀的路由。
// 整体上传就是「往附件集合里新建一条」，所以打的是集合本身（分片上传仍在 /file/upload/*）。
export const FILE_UPLOAD_URL = `${import.meta.env.VITE_API_BASE ?? '/api/v1'}/file`

/**
 * 单请求直传（≤ 单文件上限时使用）。
 *
 * `onProgress` 可选：只有走 `ArtUpload` 的队列 UI 时才需要逐字节进度，
 * 其它调用方（如编辑器内粘贴上传）不传就行。
 */
export function fileUpload(form: FormData, onProgress?: (percent: number) => void) {
  return http.post<FileRow>('/file', form, {
    onUploadProgress: (event) => {
      if (!onProgress || !event.total) {
        return
      }
      onProgress(Math.round((event.loaded / event.total) * 100))
    },
  })
}

/** 分片上传第一步的返回 */
export interface UploadInitResult {
  instant: boolean
  /** 秒传命中：直接复用已有记录 */
  file?: FileRow
  /** 非秒传：会话与分片参数 */
  upload_id?: string
  chunk_size?: number
  total_chunks?: number
  /** 已上传的分片序号（断点续传依据） */
  received?: number[]
}

export function fileUploadInit(data: {
  name: string
  size: number
  chunks: number
  hash?: string
  category_id?: number
}) {
  return http.post<UploadInitResult>('/file/upload/init', data)
}

/** 上传一片（幂等，可重传；带文件名让后端把它当文件而不是普通字段） */
export function fileUploadChunk(uploadId: string, index: number, chunk: Blob, fileName: string) {
  const form = new FormData()
  form.append('upload_id', uploadId)
  form.append('index', String(index))
  form.append('chunk', chunk, fileName)

  return http.post<{ received: number; total_chunks: number }>('/file/upload/chunk', form)
}

export function fileUploadComplete(uploadId: string) {
  return http.post<{ instant: boolean; file: FileRow }>('/file/upload/complete', { upload_id: uploadId })
}

/**
 * 业务对象附件（统一样式）。
 *
 * `ownerType` 是 `插件:模块`（如 `cccms:user`），`field` 区分同一对象的多组附件
 * （avatar / contract / 空 = 默认组）。业务页不再自己存 file_id。
 */
export interface FileOwner {
  owner_type: string
  owner_id: number
  field?: string
}

/** 某业务对象已挂载的附件（后端已补 url / 缩略图 / 类型标记） */
export function fileAttached(owner: FileOwner) {
  return http.get<FileRow[]>('/file/attached', { ...owner })
}

/** 追加挂载（幂等：已挂载的不会重复） */
export function fileAttach(owner: FileOwner, fileIds: number[]) {
  return http.post<{ attached: number; skipped: number }>('/file/actions/attach', {
    ...owner,
    file_ids: fileIds,
  })
}

/** 整体替换某组附件（表单保存时用：传当前全部附件即可） */
export function fileAttachReplace(owner: FileOwner, fileIds: number[]) {
  return http.post<{ attached: number; detached: number }>('/file/actions/attach', {
    ...owner,
    file_ids: fileIds,
    mode: 'replace',
  })
}

/** 解挂（fileIds 为空 = 清空该组） */
export function fileDetach(owner: FileOwner, fileIds: number[] = []) {
  return http.post<{ detached: number }>('/file/actions/detach', {
    ...owner,
    file_ids: fileIds,
  })
}
