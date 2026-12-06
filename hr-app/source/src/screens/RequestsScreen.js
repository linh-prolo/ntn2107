import React, { useCallback, useEffect, useState } from 'react';
import { KeyboardAvoidingView, Modal, Platform, Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { api } from '../api';
import { Badge, Button, Card, Choice, DateStepper, Empty, Field, Loading, Notice } from '../components';
import { fmtDate, fmtNumber, labelOf, LEAVE_TYPES, OT_TYPES, STATUS, toYmd } from '../format';
import { colors } from '../theme';

const KINDS = [
  { value: 'leave', icon: '🏖️', title: 'Nghỉ phép', desc: 'Tạo đơn xin nghỉ và xem lịch sử nghỉ phép' },
  { value: 'ot', icon: '⏱️', title: 'Tăng ca (OT)', desc: 'Đăng ký tăng ca và xem lịch sử tăng ca' },
];

/**
 * Mục Đơn từ: trước tiên chọn Nghỉ phép hoặc Tăng ca, sau đó mới thấy nút tạo đơn
 * và lịch sử của loại đã chọn.
 */
export default function RequestsScreen() {
  const [kind, setKind] = useState(null);

  if (!kind) {
    return (
      <ScrollView contentContainerStyle={{ padding: 16 }}>
        <Text style={styles.chooseTitle}>Bạn muốn làm việc với loại đơn nào?</Text>
        {KINDS.map((k) => (
          <Pressable key={k.value} onPress={() => setKind(k.value)} style={({ pressed }) => [styles.kindCard, pressed && { opacity: 0.7 }]}>
            <Text style={styles.kindIcon}>{k.icon}</Text>
            <View style={{ flex: 1 }}>
              <Text style={styles.kindTitle}>{k.title}</Text>
              <Text style={styles.kindDesc}>{k.desc}</Text>
            </View>
            <Text style={styles.kindArrow}>›</Text>
          </Pressable>
        ))}
      </ScrollView>
    );
  }

  return <RequestList key={kind} kind={kind} onBack={() => setKind(null)} />;
}

function RequestList({ kind, onBack }) {
  const isLeave = kind === 'leave';
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [refreshing, setRefreshing] = useState(false);
  const [formOpen, setFormOpen] = useState(false);
  const [notice, setNotice] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      setData(await api(isLeave ? 'leave.php' : 'ot.php'));
    } catch (e) {
      setError(e.message);
    } finally {
      setRefreshing(false);
    }
  }, [isLeave]);

  useEffect(() => {
    load();
  }, [load]);

  const items = data && data.items;
  const done = (msg) => {
    setFormOpen(false);
    setNotice(msg);
    load();
  };

  return (
    <View style={{ flex: 1 }}>
      <ScrollView
        contentContainerStyle={{ padding: 16 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={() => { setRefreshing(true); load(); }} />}
      >
        <View style={styles.listHead}>
          <Pressable onPress={onBack} hitSlop={10}>
            <Text style={styles.back}>‹ Chọn loại đơn</Text>
          </Pressable>
          <Text style={styles.listTitle}>{isLeave ? 'Nghỉ phép' : 'Tăng ca (OT)'}</Text>
        </View>

        <Notice text={error} />
        <Notice text={notice} tone="success" />

        {isLeave && data && data.annual_total !== null ? (
          <Card>
            <Text style={styles.quota}>
              Phép năm: đã dùng {fmtNumber(data.annual_used)} / {data.annual_total} ngày
            </Text>
          </Card>
        ) : null}

        <Button
          title={isLeave ? '+ Tạo đơn xin nghỉ' : '+ Đăng ký tăng ca'}
          onPress={() => { setNotice(''); setFormOpen(true); }}
          style={{ marginBottom: 16 }}
        />

        <Text style={styles.historyTitle}>Lịch sử</Text>
        {!items && !error ? <Loading /> : null}
        {items && items.length === 0 ? <Empty text="Chưa có đơn nào." /> : null}
        {items && items.map((r) => (isLeave ? <LeaveItem key={r.id} r={r} /> : <OtItem key={r.id} r={r} />))}
      </ScrollView>

      <Modal visible={formOpen} animationType="slide" onRequestClose={() => setFormOpen(false)}>
        {isLeave ? (
          <LeaveForm onClose={() => setFormOpen(false)} onDone={done} />
        ) : (
          <OtForm onClose={() => setFormOpen(false)} onDone={done} />
        )}
      </Modal>
    </View>
  );
}

function StatusBadge({ status }) {
  const s = STATUS[status] || { label: status, tone: 'muted' };
  return <Badge label={s.label} tone={s.tone} />;
}

function LeaveItem({ r }) {
  return (
    <Card>
      <View style={styles.itemHead}>
        <Text style={styles.itemTitle}>{labelOf(LEAVE_TYPES, r.leave_type)} · {fmtNumber(r.total_days)} ngày</Text>
        <StatusBadge status={r.status} />
      </View>
      <Text style={styles.itemLine}>
        {r.start_date === r.end_date ? fmtDate(r.start_date) : fmtDate(r.start_date) + ' – ' + fmtDate(r.end_date)}
      </Text>
      <Text style={styles.itemReason}>{r.reason}</Text>
      {r.status === 'rejected' && r.reject_reason ? <Text style={styles.reject}>Lý do từ chối: {r.reject_reason}</Text> : null}
    </Card>
  );
}

function OtItem({ r }) {
  return (
    <Card>
      <View style={styles.itemHead}>
        <Text style={styles.itemTitle}>{fmtDate(r.ot_date)} · {fmtNumber(r.hours)} giờ</Text>
        <StatusBadge status={r.status} />
      </View>
      <Text style={styles.itemLine}>
        {r.start_time}–{r.end_time} · {labelOf(OT_TYPES, r.ot_type)}{r.ot_meal_registered ? ' · Có ăn ca' : ''}
      </Text>
      <Text style={styles.itemReason}>{r.reason}</Text>
      {r.status === 'rejected' && r.reject_reason ? <Text style={styles.reject}>Lý do từ chối: {r.reject_reason}</Text> : null}
    </Card>
  );
}

function FormShell({ title, onClose, children }) {
  return (
    <KeyboardAvoidingView style={{ flex: 1, backgroundColor: colors.bg }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <View style={styles.formHeader}>
        <Text style={styles.formTitle}>{title}</Text>
        <Text style={styles.formClose} onPress={onClose}>Đóng</Text>
      </View>
      <ScrollView contentContainerStyle={{ padding: 16 }} keyboardShouldPersistTaps="handled">
        {children}
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

function LeaveForm({ onClose, onDone }) {
  const today = toYmd(new Date());
  const [type, setType] = useState('annual');
  const [start, setStart] = useState(today);
  const [end, setEnd] = useState(today);
  const [reason, setReason] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const changeStart = (v) => {
    setStart(v);
    if (end < v) setEnd(v);
  };

  const submit = async () => {
    setError('');
    if (!reason.trim()) return setError('Vui lòng nhập lý do.');
    setBusy(true);
    try {
      const res = await api('leave.php', { method: 'POST', body: { leave_type: type, start_date: start, end_date: end, reason: reason.trim() } });
      onDone(res.msg);
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <FormShell title="Đơn xin nghỉ phép" onClose={onClose}>
      <Notice text={error} />
      <Choice label="Loại nghỉ" options={LEAVE_TYPES} value={type} onChange={setType} />
      <DateStepper label="Từ ngày" value={start} onChange={changeStart} />
      <DateStepper label="Đến ngày" value={end} onChange={setEnd} min={start} />
      <Field label="Lý do" value={reason} onChangeText={setReason} multiline />
      <Button title="Gửi đơn" onPress={submit} loading={busy} />
    </FormShell>
  );
}

function OtForm({ onClose, onDone }) {
  const today = toYmd(new Date());
  const [date, setDate] = useState(today);
  const [type, setType] = useState('weekday');
  const [startTime, setStartTime] = useState('17:00');
  const [hours, setHours] = useState('2');
  const [meal, setMeal] = useState(null);
  const [reason, setReason] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const submit = async () => {
    setError('');
    const h = Number(String(hours).replace(',', '.'));
    if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(startTime.trim())) return setError('Giờ bắt đầu phải có dạng HH:MM, ví dụ 17:00.');
    if (!(h > 0) || h > 12) return setError('Số giờ OT phải lớn hơn 0 và không quá 12.');
    if (meal === null) return setError('Vui lòng chọn có đăng ký ăn tăng ca hay không.');
    if (!reason.trim()) return setError('Vui lòng nhập lý do.');
    setBusy(true);
    try {
      const res = await api('ot.php', {
        method: 'POST',
        body: { ot_date: date, ot_type: type, start_time: startTime.trim(), hours: h, ot_meal_registered: meal ? 1 : 0, reason: reason.trim() },
      });
      onDone(res.msg);
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <FormShell title="Đăng ký tăng ca" onClose={onClose}>
      <Notice text={error} />
      <DateStepper label="Ngày tăng ca" value={date} onChange={setDate} min={today} />
      <Choice label="Loại OT" options={OT_TYPES} value={type} onChange={setType} />
      <View style={{ flexDirection: 'row' }}>
        <Field label="Giờ bắt đầu (HH:MM)" value={startTime} onChangeText={setStartTime} keyboardType="numbers-and-punctuation" style={{ flex: 1, marginRight: 8 }} />
        <Field label="Số giờ" value={hours} onChangeText={setHours} keyboardType="decimal-pad" style={{ flex: 1, marginLeft: 8 }} />
      </View>
      <Choice label="Đăng ký ăn tăng ca" options={[{ value: true, label: 'Có' }, { value: false, label: 'Không' }]} value={meal} onChange={setMeal} />
      <Field label="Lý do" value={reason} onChangeText={setReason} multiline />
      <Button title="Gửi đơn" onPress={submit} loading={busy} />
    </FormShell>
  );
}

const styles = StyleSheet.create({
  quota: { fontSize: 14, color: colors.text, fontWeight: '600' },
  chooseTitle: { fontSize: 16, fontWeight: '700', color: colors.text, marginBottom: 14, marginTop: 4 },
  kindCard: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.card, borderRadius: 16, padding: 20, marginBottom: 14 },
  kindIcon: { fontSize: 36, marginRight: 16 },
  kindTitle: { fontSize: 18, fontWeight: '800', color: colors.text },
  kindDesc: { fontSize: 13, color: colors.muted, marginTop: 4 },
  kindArrow: { fontSize: 30, color: colors.primary, fontWeight: '700', marginLeft: 8 },
  listHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 12 },
  back: { fontSize: 15, color: colors.primary, fontWeight: '700' },
  listTitle: { fontSize: 17, fontWeight: '800', color: colors.text },
  historyTitle: { fontSize: 15, fontWeight: '700', color: colors.text, marginBottom: 8 },
  itemHead: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 4 },
  itemTitle: { fontSize: 15, fontWeight: '700', color: colors.text, flex: 1, paddingRight: 8 },
  itemLine: { fontSize: 14, color: colors.text, marginBottom: 2 },
  itemReason: { fontSize: 13, color: colors.muted },
  reject: { fontSize: 13, color: colors.danger, marginTop: 4 },
  formHeader: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: 16, paddingTop: Platform.OS === 'ios' ? 56 : 20, paddingBottom: 14, backgroundColor: colors.card, borderBottomWidth: 1, borderBottomColor: colors.border },
  formTitle: { fontSize: 18, fontWeight: '800', color: colors.text },
  formClose: { fontSize: 16, color: colors.primary, fontWeight: '700', padding: 4 },
});
