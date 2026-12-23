plugins {
    id("com.android.application")
    id("kotlin-android")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

android {
    namespace = "com.tngc.seedloc"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_11
        targetCompatibility = JavaVersion.VERSION_11
    }

    kotlinOptions {
        jvmTarget = JavaVersion.VERSION_11.toString()
    }

    defaultConfig {
        // TODO: Specify your own unique Application ID (https://developer.android.com/studio/build/application-id.html).
        applicationId = "com.tngc.seedloc"
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        val rawVerName = flutter.versionName ?: "1.0.0"
        val verParts = rawVerName.split(".")
        val derivedCode = if (verParts.size >= 3) {
            val maj = verParts[0].toIntOrNull() ?: 1
            val min = verParts[1].toIntOrNull() ?: 0
            val pat = verParts[2].filter { it.isDigit() }.toIntOrNull() ?: 0
            if (maj == 1 && min == 0 && pat > 0) pat else (maj * 1000 + min * 100 + pat)
        } else 1
        versionCode = maxOf(flutter.versionCode ?: 1, derivedCode)
        versionName = rawVerName
        ndk {
            abiFilters += listOf("armeabi-v7a", "arm64-v8a")
        }
    }

    packaging {
        jniLibs {
            useLegacyPackaging = true
        }
    }

    buildTypes {
        release {
            val debugSign = signingConfigs.getByName("debug")
            debugSign.enableV1Signing = true
            debugSign.enableV2Signing = true
            signingConfig = debugSign
            isMinifyEnabled = true
            isShrinkResources = false
            proguardFiles(
                getDefaultProguardFile("proguard-android-optimize.txt"),
                "proguard-rules.pro"
            )
        }
    }
}

flutter {
    source = "../.."
}
