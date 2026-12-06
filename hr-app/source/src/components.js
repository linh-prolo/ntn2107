import React from 'react';
import { ActivityIndicator, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { colors, radius } from './theme';
import { addDays, fmtDate, weekdayName } from './format';

export function Card({ children, style }) {
  return <View style={[styles.card, style]}>{children}</View>;
}

export function SectionTitle({ children }) {
  return <Text style={styles.sectionTitle}>{children}</Text>;
}

export function Button({ title, onPress, variant = 'primary', loading = false, disabled = false, style }) {
  const isDisabled = disabled || loading;
  const bg =
    variant === 'primary' ? colors.primary :
    variant === 'success' ? colors.success :
    variant === 'danger' ? colors.danger :
    'transparent';
  const fg = variant === 'outline' ? colors.primary : '#ffffff';
  return (
    <Pressable
      onPress={onPress}
      disabled={isDisabled}
      style={({ pressed }) => [
        styles.button,
        { backgroundColor: bg },
        variant === 'outline' && styles.buttonOutline,
        (pressed || isDisabled) && { opacity: 0.6 },
        style,
      ]}
    >
      {loading ? <ActivityIndicator color={fg} /> : <Text style={[styles.buttonText, { color: fg }]}>{title}</Text>}
    </Pressable>
  );
}

export function Field({ label, style, ...inputProps }) {
  return (
    <View style={[{ marginBottom: 12 }, style]}>
      {label ? <Text style={styles.label}>{label}</Text> : null}
      <TextInput placeholderTextColor="#9ca3af" style={[styles.input, inputProps.multiline && { height: 84, textAlignVertical: 'top' }]} {...inputProps} />
    </View>
  );
}

/** Nhóm nút chọn một giá trị. options: [{ value, label }] */
export function Choice({ label, options, value, onChange }) {
  return (
    <View style={{ marginBottom: 12 }}>
      {label ? <Text style={styles.label}>{label}</Text> : null}
      <View style={styles.choiceWrap}>
        {options.map((opt) => {
          const active = opt.value === value;
          return (
            <Pressable key={String(opt.value)} onPress={() => onChange(opt.value)} style={[styles.chip, active && styles.chipActive]}>
              <Text style={[styles.chipText, active && styles.chipTextActive]}>{opt.label}</Text>
            </Pressable>
          );
        })}
      </View>
    </View>
  );
}

/** Chọn ngày bằng nút lùi / tới từng ngày. value dạng "YYYY-MM-DD". */
export function DateStepper({ label, value, onChange, min }) {
  const canGoBack = !min || value > min;
  return (
    <View style={{ marginBottom: 12 }}>
      {label ? <Text style={styles.label}>{label}</Text> : null}
      <View style={styles.stepper}>
        <Pressable onPress={() => canGoBack && onChange(addDays(value, -1))} style={[styles.stepBtn, !canGoBack && { opacity: 0.3 }]}>
          <Text style={styles.stepBtnText}>‹</Text>
        </Pressable>
        <View style={{ flex: 1, alignItems: 'center' }}>
          <Text style={styles.stepValue}>{fmtDate(value)}</Text>
          <Text style={styles.stepSub}>{weekdayName(value)}</Text>
        </View>
        <Pressable onPress={() => onChange(addDays(value, 1))} style={styles.stepBtn}>
          <Text style={styles.stepBtnText}>›</Text>
        </Pressable>
      </View>
    </View>
  );
}

export function Badge({ label, tone = 'muted' }) {
  const map = {
    success: [colors.successBg, colors.success],
    warning: [colors.warningBg, colors.warning],
    danger: [colors.dangerBg, colors.danger],
    muted: ['#e5e7eb', colors.muted],
  };
  const [bg, fg] = map[tone] || map.muted;
  return (
    <View style={[styles.badge, { backgroundColor: bg }]}>
      <Text style={[styles.badgeText, { color: fg }]}>{label}</Text>
    </View>
  );
}

/** Dòng thông báo lỗi / thành công. */
export function Notice({ text, tone = 'danger' }) {
  if (!text) return null;
  const bg = tone === 'success' ? colors.successBg : tone === 'warning' ? colors.warningBg : colors.dangerBg;
  const fg = tone === 'success' ? colors.success : tone === 'warning' ? colors.warning : colors.danger;
  return (
    <View style={[styles.notice, { backgroundColor: bg }]}>
      <Text style={{ color: fg, fontSize: 14, lineHeight: 20 }}>{text}</Text>
    </View>
  );
}

export function Row({ label, value, bold }) {
  return (
    <View style={styles.row}>
      <Text style={styles.rowLabel}>{label}</Text>
      <Text style={[styles.rowValue, bold && { fontWeight: '700' }]}>{value}</Text>
    </View>
  );
}

export function Empty({ text }) {
  return <Text style={styles.empty}>{text}</Text>;
}

export function Loading() {
  return (
    <View style={{ padding: 32, alignItems: 'center' }}>
      <ActivityIndicator color={colors.primary} />
    </View>
  );
}

const styles = StyleSheet.create({
  card: { backgroundColor: colors.card, borderRadius: radius, padding: 16, marginBottom: 12 },
  sectionTitle: { fontSize: 15, fontWeight: '700', color: colors.text, marginBottom: 8, marginTop: 4 },
  button: { minHeight: 48, borderRadius: 12, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 16 },
  buttonOutline: { borderWidth: 1, borderColor: colors.primary },
  buttonText: { fontSize: 16, fontWeight: '700' },
  label: { fontSize: 13, color: colors.muted, marginBottom: 6, fontWeight: '600' },
  input: { borderWidth: 1, borderColor: colors.border, borderRadius: 10, paddingHorizontal: 12, height: 46, fontSize: 16, color: colors.text, backgroundColor: '#fff' },
  choiceWrap: { flexDirection: 'row', flexWrap: 'wrap', marginHorizontal: -4 },
  chip: { paddingHorizontal: 12, paddingVertical: 9, borderRadius: 18, borderWidth: 1, borderColor: colors.border, backgroundColor: '#fff', margin: 4 },
  chipActive: { backgroundColor: colors.primary, borderColor: colors.primary },
  chipText: { fontSize: 14, color: colors.text },
  chipTextActive: { color: '#fff', fontWeight: '700' },
  stepper: { flexDirection: 'row', alignItems: 'center', borderWidth: 1, borderColor: colors.border, borderRadius: 10, backgroundColor: '#fff' },
  stepBtn: { width: 52, height: 52, alignItems: 'center', justifyContent: 'center' },
  stepBtnText: { fontSize: 28, color: colors.primary, fontWeight: '700' },
  stepValue: { fontSize: 16, fontWeight: '700', color: colors.text },
  stepSub: { fontSize: 12, color: colors.muted },
  badge: { paddingHorizontal: 8, paddingVertical: 3, borderRadius: 10, alignSelf: 'flex-start' },
  badgeText: { fontSize: 12, fontWeight: '700' },
  notice: { borderRadius: 10, padding: 12, marginBottom: 12 },
  row: { flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 6 },
  rowLabel: { color: colors.muted, fontSize: 14, flex: 1, paddingRight: 8 },
  rowValue: { color: colors.text, fontSize: 14 },
  empty: { textAlign: 'center', color: colors.muted, paddingVertical: 24, fontSize: 14 },
});
