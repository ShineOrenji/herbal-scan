import React, { memo, useEffect, useRef } from 'react';
import { Animated, StyleSheet, TouchableOpacity } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { C, TAB_BAR } from '../constants/herbalTheme';

interface ScrollToTopButtonProps {
  visible: boolean;
  onPress: () => void;
}

export default memo(function ScrollToTopButton({ visible, onPress }: ScrollToTopButtonProps) {
  const anim = useRef(new Animated.Value(0)).current;

  useEffect(() => {
    Animated.timing(anim, {
      toValue: visible ? 1 : 0,
      duration: 200,
      useNativeDriver: true,
    }).start();
  }, [visible, anim]);

  return (
    <Animated.View
      pointerEvents={visible ? 'box-none' : 'none'}
      style={[
        styles.wrap,
        {
          opacity: anim,
          transform: [
            {
              translateY: anim.interpolate({
                inputRange: [0, 1],
                outputRange: [14, 0],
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
    right: 20,
    bottom: TAB_BAR.bottom + TAB_BAR.height + 16,
    zIndex: 90,
  },
  circleBtn: {
    width: 46,
    height: 46,
    borderRadius: 23,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: 'rgba(9, 29, 18, 0.90)',
    borderWidth: 1,
    borderColor: 'rgba(134, 239, 172, 0.42)',
    borderTopColor: 'rgba(255, 255, 255, 0.45)',
    shadowColor: '#000000',
    shadowOffset: { width: 0, height: 6 },
    shadowOpacity: 0.34,
    shadowRadius: 12,
    elevation: 8,
  },
});
