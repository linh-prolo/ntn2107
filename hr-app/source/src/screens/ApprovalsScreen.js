import React, { useCallback, useEffect, useState } from 'react';
import { Platform, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { api } from '../api';
import { Button, Card, Choice, Empty, Field, Loading, Notice } from '../components';
import { fmtDate, fmtNumber, labelOf, LEAVE_TYPES, OT_TYPES } from '../format';
import { colors } from '../theme';

export default function ApprovalsScreen({ onClose }) {
  const [data, setData] = useState(null);
  const [tab, setTab] = useState('leave');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [refreshing, setRefreshing] = useState(false);
  const [rejecting, setRejecting] = useState(null); // "leave-12" | "ot-5"
  const [reason, setReason] = useState('');
  const [busyKey, setBusyKey] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      setData(await api('approvals.php'));
    } catch (e) {
      setError(e.message);
    } finally {
      setRefreshing(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const decide = async (kind, id, decision) => {
    const key = kind + '-' + id;
    setError('');
    setNotice('');
    if (decision === 'rejected' && !reason.trim()) {
      return setError('Vui lòng nhập lý do từ chối.');
    }
    setBusyKey(key);
    try {
      const res = await api('approvals.php', { method: 'POST', body: { kind, id, decision, reason: reason.trim() } });
      setNotice(res.msg);
      setRejecting(null);
      setReason('');
      await load();
    } catch (e) {
      setError(e.message);
    } finally {
      setBusyKey('');
    }
  };

  const list = data ? (tab === 'leave' ? data.leaves : data.ots) : null;
  const tabs = [
    { value: 'leave', label: 'Nghỉ phép' + (data ? ' (' + data.leaves.length + ')' : '') },
    { value: 'ot', label: 'Tăng ca' + (data ? ' (' + data.ots.length + ')' : '') },
  ];

  return (
    <View style={{ flex: 1, backgroundColor: colors.bg }}>
      <View style={styles.header}>
        <Text style={styles.headerTitle}>Duyệt đơn</Text>
        <Text style={styles.close} onPress={onClose}>Đóng</Text>
      </View>
      <ScrollView
        contentContainerStyle={{ padding: 16 }}
        keyboardShouldPersistTaps="handled"
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={() => { setRefreshing(true); load(); }} />}
      >
        <Choice options={tabs} value={tab} onChange={(v) => { setTab(v); setRejecting(null); setReason(''); }} />
        <Notice text={error} />
        <Notice text={notice} tone="success" />
        {!data && !error ? <Loading /> : null}
        {list && list.length === 0 ? <Empty text="Không có đơn nào chờ duyệt." /> : null}

        {list && list.map((r) => {
          const key = tab + '-' + r.id;
          const busy = busyKey === key;
          return (
            <Card key={key}>
              <Text style={styles.name}>{r.full_name} ({r.employee_code})</Text>
              {r.department_name ? <Text style={styles.sub}>{r.department_name}</Text> : null}
              {tab === 'leave' ? (
                <Text style={styles.line}>
                  {labelOf(LEAVE_TYPES, r.leave_type)} · {fmtNumber(r.total_days)} ngày ·{' '}
                  {r.start_date === r.end_date ? fmtDate(r.start_date) : fmtDate(r.start_date) + ' – ' + fmtDate(r.end_date)}
                </Text>
              ) : (
                <Text style={styles.line}>
                  {fmtDate(r.ot_date)} · {r.start_time}–{r.end_time} · {fmtNumber(r.hours)} giờ · {labelOf(OT_TYPES, r.ot_type)}
                  {r.ot_meal_registered ? ' · Có ăn ca' : ''}
                </Text>
              )}
              <Text style={styles.reason}>Lý do: {r.reason}</Text>

              {rejecting === key ? (
                <View style={{ marginTop: 10 }}>
                  <Field label="Lý do từ chối" value={reason} onChangeText={setReason} autoFocus />
                  <View style={styles.actions}>
                    <Button title="Hủy" variant="outline" onPress={() => { setRejecting(null); setReason(''); }} style={styles.actionBtn} />
                    <Button title="Xác nhận từ chối" variant="danger" loading={busy} onPress={() => decide(tab, r.id, 'rejected')} style={styles.actionBtn} />
                  </View>
                </View>
              ) : (
                <View style={[styles.actions, { marginTop: 10 }]}>
                  <Button title="Từ chối" variant="outline" disabled={busy} onPress={() => { setRejecting(key); setReason(''); setError(''); }} style={styles.actionBtn} />
                  <Button title="Duyệt" variant="success" loading={busy} onPress={() => decide(tab, r.id, 'approved')} style={styles.actionBtn} />
                </View>
              )}
            </Card>
          );
        })}
      </ScrollView>
    </View>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: 16, paddingTop: Platform.OS === 'ios' ? 56 : 20, paddingBottom: 14, backgroundColor: colors.card, borderBottomWidth: 1, borderBottomColor: colors.border },
  headerTitle: { fontSize: 18, fontWeight: '800', color: colors.text },
  close: { fontSize: 16, color: colors.primary, fontWeight: '700', padding: 4 },
  name: { fontSize: 15, fontWeight: '700', color: colors.text },
  sub: { fontSize: 12, color: colors.muted, marginBottom: 4 },
  line: { fontSize: 14, color: colors.text, marginTop: 4 },
  reason: { fontSize: 13, color: colors.muted, marginTop: 4 },
  actions: { flexDirection: 'row', marginHorizontal: -4 },
  actionBtn: { flex: 1, marginHorizontal: 4, minHeight: 44 },
});
