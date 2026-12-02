import React, { memo, useEffect, useRef } from 'react';
import { Animated, StyleSheet, TouchableOpacity } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { C, TAB_BAR } from '../constants/herbalTheme';

interface ScrollToTopButtonProps {
  visible: boolean;
  onPress: () => void;
  right?: number;
  extraBottom?: number;
}

export default memo(function ScrollToTopButton({
  visible,
  onPress,
  right = 20,
  extraBottom = 0,
}: ScrollToTopButtonProps) {
  const insets = useSafeAreaInsets();
  const anim = useRef(new Animated.Value(0)).current;

  useEffect(() => {
    Animated.timing(anim, {
      toValue: visible ? 1 : 0,
      duration: 200,
      useNativeDriver: true,
    }).start();
  }, [visible, anim]);

  const bottomPos = TAB_BAR.bottom + TAB_BAR.height + insets.bottom + 12 + extraBottom;

  return (
    <Animated.View
      pointerEvents={visible ? 'box-none' : 'none'}
      style={[
        styles.wrap,
        {
          right,
          bottom: bottomPos,
          opacity: anim,
          transform: [
            {
              translateY: anim.interpolate({
                inputRange: [0, 1],
                outputRange: [12, 0],
              }),
            },
          ],
        },
      ]}
    >
      <TouchableOpacity
        activeOpacity={0.86}
        style={styles.circleBtn}
        onPress={onPress}
        accessibilityRole="button"
        accessibilityLabel="Kembali ke atas"
      >
        <Ionicons name="arrow-up" size={20} color={C.leafSoft} />
      </TouchableOpacity>
    </Animated.View>
  );
});

const styles = StyleSheet.create({
  wrap: {
    position: 'absolute',
    zIndex: 90,
  },
  circleBtn: {
    width: 44,
    height: 44,
    borderRadius: 22,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: 'rgba(9, 29, 18, 0.92)',
    borderWidth: 1,
    borderColor: 'rgba(134, 239, 172, 0.45)',
    borderTopColor: 'rgba(255, 255, 255, 0.45)',
    shadowColor: '#000000',
    shadowOffset: { width: 0, height: 6 },
    shadowOpacity: 0.34,
    shadowRadius: 12,
    elevation: 8,
  },
});
