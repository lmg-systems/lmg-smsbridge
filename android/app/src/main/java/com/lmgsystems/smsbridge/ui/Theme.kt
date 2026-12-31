package com.lmgsystems.smsbridge.ui

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.dp
import com.lmgsystems.smsbridge.ActivityLog
import com.lmgsystems.smsbridge.Phase

private val Light = lightColorScheme(
    primary = Color(0xFF2554C7), onPrimary = Color.White,
    primaryContainer = Color(0xFFDDE6FF), onPrimaryContainer = Color(0xFF102A6B),
    background = Color(0xFFF6F7FB), onBackground = Color(0xFF1B1F2A),
    surface = Color(0xFFF6F7FB), onSurface = Color(0xFF1B1F2A),
    surfaceContainerLow = Color.White, surfaceContainer = Color.White,
    surfaceVariant = Color(0xFFE4E8F2), onSurfaceVariant = Color(0xFF4A5160),
    outline = Color(0xFF747A86), outlineVariant = Color(0xFFEDF0F5),
    error = Color(0xFFB3261E), onError = Color.White,
)

private val Dark = darkColorScheme(
    // The accent is the green of the Online card, so the whole app stays in one colour family.
    primary = Color(0xFF9BE3B4), onPrimary = Color(0xFF00391C),
    primaryContainer = Color(0xFF1B5236), onPrimaryContainer = Color(0xFFD9F7E3),
    // Dark: a near-black ground and clearly lighter cards with a thin outline, so the cards stand out.
    background = Color(0xFF0B0C10), onBackground = Color(0xFFE6E7EE),
    surface = Color(0xFF0B0C10), onSurface = Color(0xFFE6E7EE),
    surfaceContainerLow = Color(0xFF22262F), surfaceContainer = Color(0xFF22262F),
    surfaceVariant = Color(0xFF353A47), onSurfaceVariant = Color(0xFFC9CCD6),
    outline = Color(0xFF8E909A), outlineVariant = Color(0xFF3A3F4C),
    error = Color(0xFFFFB4AB), onError = Color(0xFF690005),
)

/** In dark mode cards get a thin outline as well as a lighter fill; in light mode the white fill is enough. */
@Composable
fun cardBorder(): androidx.compose.foundation.BorderStroke? =
    if (isSystemInDarkTheme()) androidx.compose.foundation.BorderStroke(1.dp, MaterialTheme.colorScheme.outlineVariant) else null

@Composable
fun SmsBridgeTheme(content: @Composable () -> Unit) {
    MaterialTheme(colorScheme = if (isSystemInDarkTheme()) Dark else Light, content = content)
}

/** Colours of the status card for one phase: container, content, icon circle, main button. */
data class Tone(val bg: Color, val fg: Color, val iconBg: Color, val button: Color, val onButton: Color)

@Composable
fun toneOf(phase: Phase): Tone {
    val dark = isSystemInDarkTheme()
    val green = if (dark) Tone(Color(0xFF1B5236), Color(0xFFD9F7E3), Color(0xFF2A7A50), Color(0xFF9BE3B4), Color(0xFF00391C))
        else Tone(Color(0xFFDCF2E3), Color(0xFF0F3D22), Color(0xFFB5E3C3), Color(0xFF146C3A), Color.White)
    val blue = if (dark) Tone(Color(0xFF223C80), Color(0xFFE3EAFF), Color(0xFF3557B0), Color(0xFFB4C5FF), Color(0xFF00287A))
        else Tone(Color(0xFFDDE6FF), Color(0xFF102A6B), Color(0xFFBCCBFB), Color(0xFF2554C7), Color.White)
    val amber = if (dark) Tone(Color(0xFF5E3A08), Color(0xFFFFE3C2), Color(0xFF8A5A12), Color(0xFFFFBF73), Color(0xFF462A00))
        else Tone(Color(0xFFFFE7C7), Color(0xFF4A2800), Color(0xFFFFD08F), Color(0xFF7A4300), Color.White)
    val red = if (dark) Tone(Color(0xFF702420), Color(0xFFFFE1DC), Color(0xFF9A3630), Color(0xFFFFB4AB), Color(0xFF690005))
        else Tone(Color(0xFFFDE2DF), Color(0xFF5C0F0A), Color(0xFFF8BDB6), Color(0xFFB3261E), Color.White)
    val grey = if (dark) Tone(Color(0xFF353A47), Color(0xFFE6E7EE), Color(0xFF4A5060), Color(0xFF9BE3B4), Color(0xFF00391C))
        else Tone(Color(0xFFE6E8EE), Color(0xFF2A2F3A), Color(0xFFCFD3DC), Color(0xFF146C3A), Color.White)
    return when (phase) {
        Phase.ONLINE -> green
        Phase.SENDING, Phase.STARTING -> blue
        Phase.NO_NETWORK, Phase.SUSPENDED, Phase.LOCKED -> amber
        Phase.SERVER_UNREACHABLE, Phase.SERVER_ERROR -> red
        Phase.PAUSED, Phase.STOPPED -> grey
    }
}

val Ok = Color(0xFF1E8E4A)
val Warn = Color(0xFFC77700)
val Bad = Color(0xFFB3261E)
val Info = Color(0xFF2554C7)
val Neutral = Color(0xFF8A909C)

fun kindColor(kind: ActivityLog.Kind) = when (kind) {
    ActivityLog.Kind.OK -> Ok
    ActivityLog.Kind.INFO -> Info
    ActivityLog.Kind.WARN -> Warn
    ActivityLog.Kind.ERROR -> Bad
    ActivityLog.Kind.NEUTRAL -> Neutral
}
