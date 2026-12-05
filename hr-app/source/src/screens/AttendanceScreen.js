import React, { useCallback, useEffect, useState } from 'react';
import { RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import * as ImagePicker from 'expo-image-picker';
import * as Location from 'expo-location';
import { api, getDeviceId } from '../api';
import { Badge, Button, Card, Empty, Loading, Notice, SectionTitle } from '../components';
import { fmtDate, fmtNumber, fmtTime, pad2, weekdayName } from '../format';
import { colors } from '../theme';

function useClock() {
  const [now, setNow] = useState(new Date());
  useEffect(() => {
    const t = setInterval(() => setNow(new Date()), 1000);
    return () => clearInterval(t);
  }, []);
  return pad2(now.getHours()) + ':' + pad2(now.getMinutes()) + ':' + pad2(now.getSeconds());
}

export default function AttendanceScreen() {
  const clock = useClock();
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [busy, setBusy] = useState(false);
  const [step, setStep] = useState('');
  const [notice, setNotice] = useState(null);

  const load = useCallback(async () => {
    try {
      setData(await api('attendance.php'));
    } catch (e) {
      setNotice({ tone: 'danger', text: e.message });
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const punch = async (action) => {
    setNotice(null);
    setBusy(true);
    try {
      setStep('Đang lấy vị trí…');
      const locPerm = await Location.requestForegroundPermissionsAsync();
      if (!locPerm.granted) {
        throw new Error('Bạn cần cho phép ứng dụng dùng vị trí để chấm công (Cài đặt > Quyền riêng tư > Vị trí).');
      }
      const pos = await Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.High });

      setStep('Chụp ảnh xác nhận…');
      const camPerm = await ImagePicker.requestCameraPermissionsAsync();
      if (!camPerm.granted) {
        throw new Error('Bạn cần cho phép ứng dụng dùng camera để chụp ảnh chấm công.');
      }
      const shot = await ImagePicker.launchCameraAsync({
        mediaTypes: ['images'],
        cameraType: ImagePicker.CameraType.front,
        quality: 0.3,
        base64: true,
        allowsEditing: false,
      });
      if (shot.canceled || !shot.assets || !shot.assets[0] || !shot.assets[0].base64) {
        throw new Error('Bạn chưa chụp ảnh nên chưa chấm công.');
      }

      setStep('Đang gửi…');
      const res = await api('attendance.php', {
        method: 'POST',
        timeout: 60000,
        body: {
          action,
          lat: pos.coords.latitude,
          lng: pos.coords.longitude,
          photo: shot.assets[0].base64,
          device_id: await getDeviceId(),
        },
      });
      setNotice({ tone: res.warning ? 'warning' : 'success', text: res.msg });
      await load();
    } catch (e) {
      setNotice({ tone: 'danger', text: e.message || 'Không chấm công được. Vui lòng thử lại.' });
    } finally {
      setBusy(false);
      setStep('');
    }
  };

  if (loading) return <Loading />;

  const today = data && data.today;
  const next = data ? data.next_action : 'check_in';
  const todayYmd = data ? data.server_time.slice(0, 10) : '';

  return (
    <ScrollView
      contentContainerStyle={{ padding: 16 }}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={() => { setRefreshing(true); load(); }} />}
    >
      <Card style={{ alignItems: 'center' }}>
        {todayYmd ? <Text style={styles.date}>{weekdayName(todayYmd)}, {fmtDate(todayYmd)}</Text> : null}
        <Text style={styles.clock}>{clock}</Text>
        {data && data.shift ? (
          <Text style={styles.shift}>{data.shift.name} ({data.shift.start_time}–{data.shift.end_time})</Text>
        ) : (
          <Text style={styles.shift}>Chưa được xếp ca</Text>
        )}

        <View style={styles.inout}>
          <View style={styles.inoutCol}>
            <Text style={styles.inoutLabel}>Giờ vào</Text>
            <Text style={styles.inoutValue}>{today ? fmtTime(today.check_in) : '--:--'}</Text>
            {today && today.is_late ? <Badge tone="warning" label={'Trễ ' + today.late_minutes + ' phút'} /> : null}
          </View>
          <View style={styles.inoutCol}>
            <Text style={styles.inoutLabel}>Giờ ra</Text>
            <Text style={styles.inoutValue}>{today ? fmtTime(today.check_out) : '--:--'}</Text>
            {today && today.early_leave ? <Badge tone="warning" label={'Sớm ' + today.early_leave_minutes + ' phút'} /> : null}
          </View>
        </View>

        {notice ? <View style={{ alignSelf: 'stretch' }}><Notice tone={notice.tone} text={notice.text} /></View> : null}

        {next === 'done' ? (
          <Badge tone="success" label="Đã hoàn thành chấm công hôm nay" />
        ) : (
          <Button
            title={busy ? step || 'Đang xử lý…' : next === 'check_in' ? 'CHẤM CÔNG VÀO' : 'CHẤM CÔNG RA'}
            variant={next === 'check_in' ? 'primary' : 'success'}
            disabled={busy}
            onPress={() => punch(next)}
            style={{ alignSelf: 'stretch', minHeight: 60 }}
          />
        )}
        <Text style={styles.hint}>Cần bật GPS và chụp ảnh khuôn mặt khi chấm công.</Text>
      </Card>

      {data ? (
        <View style={styles.stats}>
          <Stat label="Ngày công" value={fmtNumber(data.stats.work_days)} />
          <Stat label="Giờ làm" value={fmtNumber(data.stats.work_hours)} />
          <Stat label="Đi trễ" value={fmtNumber(data.stats.late_count)} />
          <Stat label="Quên chấm ra" value={fmtNumber(data.stats.missing_checkout)} warn={data.stats.missing_checkout > 0} />
        </View>
      ) : null}

      <SectionTitle>Lịch sử tháng {data ? data.month + '/' + data.year : ''}</SectionTitle>
      {data && data.history.length === 0 ? <Empty text="Chưa có lịch sử chấm công." /> : null}
      {data && data.history.map((log) => (
        <Card key={log.id} style={styles.histRow}>
          <View style={{ flex: 1 }}>
            <Text style={styles.histDate}>{fmtDate(log.work_date)}</Text>
            <Text style={styles.histSub}>{weekdayName(log.work_date)}</Text>
          </View>
          <View style={{ alignItems: 'flex-end' }}>
            <Text style={styles.histTime}>{fmtTime(log.check_in)} – {fmtTime(log.check_out)}</Text>
            <View style={{ flexDirection: 'row', marginTop: 4 }}>
              {log.is_late ? <Badge tone="warning" label={'Trễ ' + log.late_minutes + "'"} /> : null}
              {log.check_in && !log.check_out && log.work_date < todayYmd ? <View style={{ marginLeft: 4 }}><Badge tone="danger" label="Quên chấm ra" /></View> : null}
            </View>
          </View>
        </Card>
      ))}
    </ScrollView>
  );
}

function Stat({ label, value, warn }) {
  return (
    <View style={styles.stat}>
      <Text style={[styles.statValue, warn && { color: colors.danger }]}>{value}</Text>
      <Text style={styles.statLabel}>{label}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  date: { color: colors.muted, fontSize: 14, fontWeight: '600' },
  clock: { fontSize: 40, fontWeight: '800', color: colors.text, marginVertical: 4 },
  shift: { color: colors.primary, fontSize: 14, fontWeight: '600', marginBottom: 12 },
  inout: { flexDirection: 'row', alignSelf: 'stretch', marginBottom: 14 },
  inoutCol: { flex: 1, alignItems: 'center' },
  inoutLabel: { color: colors.muted, fontSize: 13 },
  inoutValue: { fontSize: 24, fontWeight: '700', color: colors.text, marginVertical: 2 },
  hint: { color: colors.muted, fontSize: 12, marginTop: 10, textAlign: 'center' },
  stats: { flexDirection: 'row', marginHorizontal: -4, marginBottom: 12 },
  stat: { flex: 1, backgroundColor: colors.card, borderRadius: 12, paddingVertical: 12, marginHorizontal: 4, alignItems: 'center' },
  statValue: { fontSize: 18, fontWeight: '800', color: colors.text },
  statLabel: { fontSize: 11, color: colors.muted, marginTop: 2, textAlign: 'center' },
  histRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 12 },
  histDate: { fontSize: 15, fontWeight: '700', color: colors.text },
  histSub: { fontSize: 12, color: colors.muted },
  histTime: { fontSize: 15, color: colors.text, fontWeight: '600' },
});
