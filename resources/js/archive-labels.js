export const labels = { incoming: 'الوارد', outgoing: 'الصادر', circular: 'التعاميم' };

export const statuses = {
    draft: 'مسودة',
    submitted: 'بانتظار الاعتماد',
    pending_archive: 'بانتظار الأرشفة',
    archived: 'مؤرشف',
    issued: 'معتمد',
    sent: 'مرسل',
};

export const channels = { email: 'بريد إلكتروني', outgoing: 'كتاب صادر', other: 'طريقة أخرى' };

export const eventLabels = {
    number_changed: 'تغيير رقم الكتاب',
    incoming_registered: 'تم تسجيل الوارد',
    incoming_draft_saved: 'حُفظ الوارد',
    status_changed: 'تغيرت الحالة',
    note_added: 'أُضيفت ملاحظة',
    reply_added: 'سُجل رد',
    draft_created: 'أُنشئت مسودة',
    document_version_deleted: 'حُذفت نسخة معتمدة سابقة',
    outgoing_pdf_replaced: 'استُبدل ملف الصادر الرئيسي',
    record_content_updated: 'عُدّلت بيانات المعاملة',
    draft_updated: 'عُدلت المسودة',
    issue_number_reserved: 'حُجز رقم الإصدار',
    document_issued: 'تم الاعتماد والإصدار',
    attachment_added: 'أُضيف مرفق',
    deadline_extended: 'مُددت المهلة',
    circular_recipients_captured: 'سجلت قائمة الاتحادات العربية',
    document_details_extracted: 'استخرجت التفاصيل من ملف PDF',
    circular_recipient_exemption_changed: 'حدث إعفاء اتحاد',
    circular_recipient_deadline_extended: 'مددت مهلة اتحاد',
    circular_recipient_reply_changed: 'حدثت متابعة رد اتحاد',
    deadline_closed: 'أُغلقت المهلة',
    reply_linked: 'رُبط وارد كرد',
    reply_unlinked: 'أُلغي ربط وارد',
    record_tags_changed: 'تغيرت الوسوم',
    tags_changed: 'تغيرت الوسوم',
    submitted_for_approval: 'أُرسل للاعتماد',
    note_deleted: 'حُذفت ملاحظة',
    reply_deleted: 'حُذف رد',
    approval_approved: 'تم الاعتماد',
    approval_returned: 'أُعيد للتعديل',
    attachment_deleted: 'حُذف مرفق',
};

export const fieldLabels = {
    subject: 'العنوان', body: 'التفاصيل', organization_id: 'الجهة', signer_id: 'الموقع',
    received_on: 'تاريخ الوصول', received_via: 'طريقة الوصول',
    source_document_number: 'رقم كتاب الجهة', source_document_date: 'تاريخ كتاب الجهة',
    addressee_name: 'اسم المخاطَب', addressee_title: 'صفة المخاطَب',
    draft_document_date: 'تاريخ الكتاب', original_due_on: 'آخر مهلة', deadline_description: 'وصف المهلة',
};

export function statusOf(record) {
    if (record.record_type === 'incoming') return record.incoming_status === 'archived' ? 'archived' : 'pending_archive';
    return record.sent_at ? 'sent' : record.issued_at ? 'issued' : record.approval_status === 'submitted' ? 'submitted' : 'draft';
}

export function statusAction(record) {
    const status = statusOf(record);
    if (record.record_type === 'incoming') {
        if (status === 'pending_archive') return { status: 'archived', label: 'أرشفة الوارد' };
    } else if (status === 'issued') {
        return { status: 'sent', label: 'تسجيل الإرسال' };
    }
    return null;
}

export function recordUrl(recordType, id) {
    return '/records/' + recordType + '/' + id;
}
