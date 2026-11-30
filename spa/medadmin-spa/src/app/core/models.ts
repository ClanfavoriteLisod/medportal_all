/** Типы ответов API (см. docs/API.md и docs/openapi.yaml клиники). Время — unix-секунды. */

export interface Page<T> { data: T; meta: Record<string, any>; }

export interface User {
  id: number; username: string; display_name: string;
  /** Язык интерфейса из профиля (общий с основным порталом) и доступные языки. */
  language?: string; languages?: Record<string, string>;
  permissions: { medadmin: boolean; doctor: boolean; system: boolean };
  /** Режим «Дивитись як» (только у IT): can — можно переключать, active — выбранная роль, roles — список ролей. */
  /** Роли пользователя (при «Дивитись як» — выбранная) и все права и роли, по которым проходит проверка доступа (как `Yii::$app->user->can`). */
  roles?: string[]; can?: string[]; menu?: string[];
  view_as?: { can: boolean; active: string | null; roles: { name: string; description: string }[] };
}

export interface Tokens { access_token: string; refresh_token: string; expires_in: number; user?: User; }

export interface PatientRow {
  id: number; moid: string; fullname: string | null; dob: string | null; sex: string | null;
  deceased: boolean; test: boolean; cabinet?: { status: string } | null;
  /** Только в списке у мед.администратора: ИД по подразделениям, первичное подразделение, администраторы в МИС по карточкам. */
  ids?: { id: string; branch: string }[]; primary_branch?: string | null; admins?: { name: string; branch: string }[];
}

/** Значения фильтров списка пациентов: подразделения и администраторы. */
export interface PatientFilters { branches: { id: number; name: string }[]; admins: { id: number; name: string }[]; }

export interface PatientCard extends PatientRow {
  address: string | null; email: string | null;
  portal_contact?: { name: string; phone: string } | null;
  primary_branch?: string | null;
  events_count?: number;
  notifications_count?: number;
  consent?: { state: 'ok' | 'old' | 'none'; at: number } | null;
  /** Постоянное предупреждение (кабинет не зарегистрирован / нет согласия); null — всё в порядке. */
  notice?: string | null;
  cards: {
    id: number; branch_id: number; branch: string | null; mis_pt_id: string; mis_moid: string; branch_moid: string | null; fullname: string | null; dob: string | null;
    sex: string | null; email: string | null; city: string | null; address: string | null; alive: boolean; changed_in_mis: string;
    admin: { staff_id: string | null; name: string | null; mapped: boolean; me: boolean };
  }[];
  study_decisions: { study_iuid: string; decision: string }[];
  cabinet?: Cabinet;
}

export interface Cabinet {
  status: string; phone: string | null; notify_phone: string | null; notify_email: string | null;
  sms_enabled: boolean; email_enabled: boolean;
  password_issued_at: number | null; password_changed_at: number | null; link_issued_at: number | null; registered_at: number;
  /** Вход заблокирован после неудачных попыток до этого времени (unix) или null. */
  locked_until?: number | null;
}

export interface Credentials {
  password: string | null; password_issued_at: number | null; password_changed_at: number | null;
  link_url: string | null; link_issued_at: number | null;
}

/** Недавно открытый пациент (журнал сотрудника): подсказка в пустом поле поиска. */
export interface Recent { id: number; name: string; dob: string; branches: string; flags: string; opened_at: number; }

export interface Suggestion { id: number; name: string; dob: string; why: string; text: string; branches: string; flags: string; }

export interface PipelineStep { name: string; state: string; note: string; }

/** Ход подготовки исследования для пациента: скачивание, обработка, пакование, выгрузка, передача на портал. */
export interface Pipeline {
  overall: string; state: string; percent: number; steps: PipelineStep[];
  current: { name: string; count: string | null; percent: number | null } | null; error: string | null;
}

export interface Study {
  study_iuid: string; study_datetime: string | null; modality: string | null; description: string | null;
  created_time: string | null; added_by?: string[]; institution: string[]; pat_id: string | null; pat_name: string | null; pat_birthdate: string | null;
  dob_state: string | null; external: boolean; body_part: string | null; num_series: number; num_instances: number; servers?: string[];
  decision: string | null; decided_at: number | null; events_count?: number;
  guest?: { url: string | null } | null;
  /** Архив удалён воркером по сроку хранения (unix-время); архива с тех пор нет. */
  archive_removed_at?: number | null;
  from_patient?: boolean;
  size: { bytes: number; files: number; instances: number } | null;
  job: { status: string; status_label?: string; error: string | null } | null;
  pipeline: Pipeline;
  archive: {
    status: string; upload_status: string; progress: number | null; upload_progress: number | null; size: number | null;
    expires_at: number | null; retention_state: string | null; open_count: number; error: string | null;
    can_rebuild?: boolean; can_delete?: boolean;
  } | null;
}

export interface Doc {
  id: number; uid: string; patient_id: number; doc_type: string; doc_date: string; comment: string | null;
  filename: string; mime: string; size: number; version: number; published: boolean;
  events_count?: number; can_reupload?: boolean;
  status: { code: string; label: string }; source: string; studies: string[]; uploaded_at: number;
  expires_at: number | null; open_count: number; cloud_current?: boolean;
  versions?: { version: number; filename: string; size: number; uploaded_at: number }[];
}

export interface Share {
  tag: string; source?: string; state?: string; study_uid: string; study_label: string; created_at: number; expires_at: number | null; revoked_at: number | null;
  active: boolean; opens: number; url: string | null;
  info?: { modality: string | null; description: string | null; date: string | null; series: number | null; images: number | null; archive_size: number | null; docs: { filename: string; doc_type: string }[] };
}

export interface PatientEvent {
  id: number; entity: string; entity_key: string; action: string; detail: string | null; text: string | null; section: string;
  user: { id: number; name: string | null } | null; created_at: number;
}

export interface PortalEvent {
  id: number; type: string; label: string; warning: boolean; patient_id: number | null; patient?: { id: number; name: string } | null; created_at: number; ip?: string;
}

export interface Upload {
  id: number; patient: { id: number | null; name: string | null; moid: string | null };
  kind: 'study' | 'document'; filename: string; download_name: string; size: number; normalized_size: number | null;
  status: { code: string; label: string }; doc_type: string | null; doc_date: string | null; modality: string | null;
  clinic_name: string | null; comment: string | null; reason: string | null; error: string | null;
  rejected_by_admin: boolean; has_archive_password: boolean; portal_informed: boolean; document_id: number | null; preview_mime?: string | null; doc_type_label?: string | null; modality_label?: string | null; on_server?: boolean; storage_label?: string | null; target: string; identity_issues?: string[]; study_uid?: string | null; file_available?: boolean; file_until?: number | null; patient_removed_at?: number | null;
  report: any; uploaded_at: number; decided_at: number | null;
  actions: { download: boolean; view?: boolean; accept: boolean; reject: boolean; restore: boolean; done: boolean; delete: boolean };
  archive_password?: string | null;
}

/** Строка поиска «Исследования в PACS» (GET /pacs-studies). */
export interface PacsStudyRow {
  study_iuid: string; study_datetime: string | null; created_time: string | null; description: string | null; accession_no: string | null;
  modality: string | null; num_series: number; num_instances: number; pat_id: string; pat_name: string; pat_birthdate: string | null;
  patient_id: number | null; added_by: string[]; servers: string[];
}

export interface RetentionItem {
  kind: 'archive' | 'document'; id: number; patient: { id: number; name: string | null };
  title: string; study_uid: string | null; expires_at: number | null; state: string | null; extended_count: number; label: string; open_count: number;
}

export interface RetentionRequest {
  id: number; patient: { id: number; name: string | null }; study_uid: string;
  status: { code: string; label: string }; note: string | null; requested_at: number; done_at: number | null;
}

export const DOC_TYPES: Record<string, string> = {
  description: 'Описание исследования', conclusion: 'Заключение', discharge: 'Выписка', prescription: 'Назначение', other: 'Другое',
};

/** Задание скачивания исследования из PACS и его архив (вкладка «Завантаження з PACS», только IT). */
export interface Job {
  id: number; patient?: { id: number; name: string | null } | null; study_iuid: string; study_label: string; status: string; status_label: string; attempts: number; created_at: number;
  files_got: number | null; files_expected: number | null; warning?: string | null;
  compress: { done: number | null; total: number | null; before: number | null; after: number | null };
  prepare: { done: number | null; total: number | null };
  error: string | null; log: string | null; compress_log: string | null; prepare_log: string | null;
  can_retry: boolean; can_cancel: boolean;
  archive: {
    id: number; status: string; status_label: string; name: string | null; size: number | null; password: string | null; error: string | null;
    upload_status: string; upload_label: string; upload_error: string | null; expires_at: number | null; log: string | null;
    can_retry: boolean; can_upload_retry: boolean;
  } | null;
}

/** Сообщение пациенту (SMS или email) из истории уведомлений — вкладка «Уведомления». */
export interface PatientNotification {
  id: number; channel: 'sms' | 'email'; kind: string; kind_label: string; ref_label: string | null; address: string;
  subject: string | null; text: string; status: string; status_label: string; attempts: number; error: string | null;
  created_at: number; sent_at: number | null;
}

/** Уведомление сотруднику (ответ GET /inbox): текст уже собран на языке сотрудника. */
export interface StaffNotice {
  id: number; kind: string; audience: string; severity: 'info' | 'success' | 'warning' | 'danger';
  title: string; text: string; patient: { id: number; name: string | null } | null;
  study_iuid: string | null; created_at: number; read_at: number | null;
}

/** Настройки уведомлений сотрудника (GET/PUT /inbox/prefs): куда присылать по умолчанию и по видам ('' у вида — как по умолчанию). */
export interface InboxPrefs {
  default: string; channels: Record<string, string>;
  kinds: { kind: string; audience: string; title: string; channel: string }[];
  email: string | null; email_global: boolean;
}
