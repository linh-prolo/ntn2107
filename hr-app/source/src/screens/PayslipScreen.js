import React, { useCallback, useEffect, useState } from 'react';
import { RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { api } from '../api';
import { Button, Card, Choice, Empty, Loading, Notice, Row, SectionTitle } from '../components';
import { printPayslip } from '../payslipPrint';
import { fmtDate, fmtMoney, fmtNumber } from '../format';
import { colors } from '../theme';

export default function PayslipScreen() {
  const [periods, setPeriods] = useState(null);
  const [selected, setSelected] = useState(null);
  const [slip, setSlip] = useState(null);
  const [error, setError] = useState('');
  const [refreshing, setRefreshing] = useState(false);
  const [printing, setPrinting] = useState(false);

  const loadList = useCallback(async () => {
    setError('');
    try {
      const data = await api('payslips.php');
      setPeriods(data.items);
      setSelected((cur) => (cur && data.items.some((p) => p.period_id === cur) ? cur : data.items.length ? data.items[0].period_id : null));
    } catch (e) {
      setError(e.message);
    } finally {
      setRefreshing(false);
    }
  }, []);

  useEffect(() => {
    loadList();
  }, [loadList]);

  useEffect(() => {
    if (!selected) {
      setSlip(null);
      return;
    }
    let cancelled = false;
    setSlip(null);
    api('payslips.php', { query: { period_id: selected } })
      .then((d) => { if (!cancelled) setSlip(d); })
      .catch((e) => { if (!cancelled) setError(e.message); });
    return () => { cancelled = true; };
  }, [selected]);

  return (
    <ScrollView
      contentContainerStyle={{ padding: 16 }}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={() => { setRefreshing(true); loadList(); }} />}
    >
      <Notice text={error} />
      {!periods && !error ? <Loading /> : null}
      {periods && periods.length === 0 ? <Empty text="Chưa có phiếu lương nào được duyệt." /> : null}

      {periods && periods.length > 0 ? (
        <Choice
          label="Kỳ lương"
          options={periods.slice(0, 12).map((p) => ({ value: p.period_id, label: 'T' + p.period_month + '/' + p.period_year }))}
          value={selected}
          onChange={setSelected}
        />
      ) : null}

      {selected && !slip && !error ? <Loading /> : null}

      {slip ? (
        <View>
          <Card style={{ alignItems: 'center' }}>
            <Text style={styles.netLabel}>Thực nhận tháng {slip.period_month}/{slip.period_year}</Text>
            <Text style={styles.net}>{fmtMoney(slip.net_salary)}</Text>
            <Text style={styles.period}>{fmtDate(slip.period_from)} – {fmtDate(slip.period_to)}</Text>
          </Card>

          <Card>
            <Row label="Ngày công thực tế / chuẩn" value={fmtNumber(slip.workdays.actual) + ' / ' + slip.workdays.standard} />
            <Row label="Nghỉ phép hưởng lương" value={fmtNumber(slip.workdays.paid_leave)} />
            <Row label="Tổng ngày tính lương" value={fmtNumber(slip.workdays.total_paid)} bold />
          </Card>

          {slip.sections.filter((s) => s.lines.length > 0).map((s) => (
            <View key={s.title}>
              <SectionTitle>{s.title}</SectionTitle>
              <Card>
                {s.lines.map((l) => (
                  <Row key={l.label} label={l.label} value={(s.title === 'Khấu trừ' ? '-' : '') + fmtMoney(l.amount)} />
                ))}
              </Card>
            </View>
          ))}

          <Card>
            <Row label="Tổng thu nhập (gross)" value={fmtMoney(slip.gross_salary)} bold />
            <Row label="Thực nhận (net)" value={fmtMoney(slip.net_salary)} bold />
          </Card>
          {slip.remark ? <Text style={styles.remark}>Ghi chú: {slip.remark}</Text> : null}
          <Button
            title="Xem / in phiếu lương chi tiết"
            variant="outline"
            loading={printing}
            onPress={async () => {
              setError('');
              setPrinting(true);
              try {
                await printPayslip(slip.period_id);
              } catch (e) {
                setError(e.message || 'Không in được phiếu lương.');
              } finally {
                setPrinting(false);
              }
            }}
            style={{ marginBottom: 16 }}
          />
        </View>
      ) : null}
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  netLabel: { color: colors.muted, fontSize: 14 },
  net: { fontSize: 30, fontWeight: '800', color: colors.success, marginVertical: 4 },
  period: { color: colors.muted, fontSize: 13 },
  remark: { color: colors.muted, fontSize: 13, marginBottom: 16 },
});
