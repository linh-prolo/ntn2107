import React, { useCallback, useEffect, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { WebView } from 'react-native-webview';
import { api } from '../api';
import { Button, Empty, Loading, Notice } from '../components';
import { fetchPayslipHtml, printPayslipHtml, toPhoneHtml } from '../payslipPrint';
import { colors } from '../theme';

/**
 * Mục Lương: chọn kỳ ở hàng trên, bên dưới hiển thị ngay phiếu lương chi tiết
 * (cùng mẫu với trang slip_print.php trên web).
 */
export default function PayslipScreen() {
  const [periods, setPeriods] = useState(null);
  const [selected, setSelected] = useState(null);
  const [html, setHtml] = useState('');
  const [error, setError] = useState('');
  const [loadingSlip, setLoadingSlip] = useState(false);
  const [printing, setPrinting] = useState(false);

  const loadList = useCallback(async () => {
    setError('');
    try {
      const data = await api('payslips.php');
      setPeriods(data.items);
      setSelected((cur) => (cur && data.items.some((p) => p.period_id === cur) ? cur : data.items.length ? data.items[0].period_id : null));
    } catch (e) {
      setError(e.message);
    }
  }, []);

  useEffect(() => {
    loadList();
  }, [loadList]);

  useEffect(() => {
    if (!selected) {
      setHtml('');
      return;
    }
    let cancelled = false;
    setHtml('');
    setError('');
    setLoadingSlip(true);
    fetchPayslipHtml(selected)
      .then((h) => { if (!cancelled) setHtml(h); })
      .catch((e) => { if (!cancelled) setError(e.message); })
      .finally(() => { if (!cancelled) setLoadingSlip(false); });
    return () => { cancelled = true; };
  }, [selected]);

  const print = async () => {
    setError('');
    setPrinting(true);
    try {
      await printPayslipHtml(html);
    } catch (e) {
      setError(e.message || 'Không in được phiếu lương.');
    } finally {
      setPrinting(false);
    }
  };

  return (
    <View style={{ flex: 1 }}>
      {periods && periods.length > 0 ? (
        <View style={styles.bar}>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.chips}>
            {periods.map((p) => {
              const active = p.period_id === selected;
              return (
                <Pressable key={p.period_id} onPress={() => setSelected(p.period_id)} style={[styles.chip, active && styles.chipActive]}>
                  <Text style={[styles.chipText, active && styles.chipTextActive]}>T{p.period_month}/{p.period_year}</Text>
                </Pressable>
              );
            })}
          </ScrollView>
        </View>
      ) : null}

      {error ? <View style={{ padding: 16, paddingBottom: 0 }}><Notice text={error} /></View> : null}
      {!periods && !error ? <Loading /> : null}
      {periods && periods.length === 0 ? <Empty text="Chưa có phiếu lương nào được duyệt." /> : null}
      {loadingSlip ? <Loading /> : null}

      {html ? (
        <View style={{ flex: 1 }}>
          <WebView
            originWhitelist={['*']}
            source={{ html: toPhoneHtml(html) }}
            style={styles.web}
            javaScriptEnabled={false}
            scalesPageToFit
            setBuiltInZoomControls
            setDisplayZoomControls={false}
          />
          <View style={styles.footer}>
            <Button title="In / Lưu PDF" variant="outline" onPress={print} loading={printing} style={{ minHeight: 42 }} />
          </View>
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  bar: { backgroundColor: colors.card, borderBottomWidth: 1, borderBottomColor: colors.border },
  chips: { paddingHorizontal: 12, paddingVertical: 10 },
  chip: { paddingHorizontal: 14, paddingVertical: 8, borderRadius: 18, borderWidth: 1, borderColor: colors.border, backgroundColor: '#fff', marginRight: 8 },
  chipActive: { backgroundColor: colors.primary, borderColor: colors.primary },
  chipText: { fontSize: 14, color: colors.text },
  chipTextActive: { color: '#fff', fontWeight: '700' },
  web: { flex: 1, backgroundColor: '#fff' },
  footer: { paddingHorizontal: 16, paddingVertical: 8, backgroundColor: colors.card, borderTopWidth: 1, borderTopColor: colors.border },
});
